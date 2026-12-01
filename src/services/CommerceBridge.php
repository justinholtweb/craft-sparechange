<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use Craft;
use craft\base\Component;
use craft\base\Model;
use craft\events\DefineRulesEvent;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\enums\DonationStatus;
use justinholtweb\sparechange\enums\EventType;
use justinholtweb\sparechange\enums\PaymentMode;
use justinholtweb\sparechange\enums\TributeType;
use justinholtweb\sparechange\helpers\Money;
use justinholtweb\sparechange\models\Edition;
use justinholtweb\sparechange\models\GatewayEvent;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\validators\DonationLineItemValidator;
use yii\base\Event;
use yii\db\IntegrityException;

/**
 * Commerce mode: donations through a Commerce cart, landing in Spare Change's ledger.
 *
 * Uses Commerce's own Donation purchasable — the right cart primitive — and adds what it lacks:
 * Spare Change options on the line item (`options[sparechange][campaign|form|fund|…]`), validated
 * as line item rules so a forged campaign is a cart error, and one ledger donation per donation
 * line item once the order is **paid**. Commerce's payment verification is the proof; the line
 * item id is the transaction reference, so the unique index makes a doubled event harmless.
 *
 * Commerce is a soft dependency: nothing here is touched unless Commerce is installed and enabled,
 * and its classes are referenced by name only inside the handlers.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class CommerceBridge extends Component
{
    // Constants
    // =========================================================================

    public const GATEWAY = 'commerce';
    public const OPTIONS_KEY = 'sparechange';

    // Public Methods
    // =========================================================================

    public function isAvailable(): bool
    {
        return class_exists(\craft\commerce\Plugin::class)
            && Craft::$app->getPlugins()->isPluginEnabled('commerce');
    }

    /** Commerce's donation purchasable, if it's set up. */
    public function getDonationPurchasable(): ?\craft\commerce\elements\Donation
    {
        if (!$this->isAvailable()) {
            return null;
        }

        return \craft\commerce\elements\Donation::find()->status(null)->one();
    }

    public function registerHandlers(): void
    {
        if (!$this->isAvailable()) {
            return;
        }

        Event::on(\craft\commerce\models\LineItem::class, Model::EVENT_DEFINE_RULES, function(DefineRulesEvent $event) {
            $event->rules[] = [['options'], DonationLineItemValidator::class, 'skipOnEmpty' => false];
        });

        Event::on(\craft\commerce\elements\Order::class, \craft\commerce\elements\Order::EVENT_AFTER_ORDER_PAID, function(Event $event) {
            /** @var \craft\commerce\elements\Order $order */
            $order = $event->sender;

            try {
                $this->recordOrder($order);
            } catch (\Throwable $e) {
                // Never break checkout: the order is paid whatever the ledger thinks. Log loudly;
                // `spare-change/donations/import-commerce` can catch it up.
                Craft::error("Could not record donations for order {$order->number}: {$e->getMessage()}", 'spare-change');
            }
        });

        Event::on(\craft\commerce\services\Payments::class, \craft\commerce\services\Payments::EVENT_AFTER_REFUND_TRANSACTION, function(\craft\commerce\events\RefundTransactionEvent $event) {
            try {
                $order = $event->refundTransaction->getOrder();

                if ($order !== null) {
                    $this->recordRefund($order);
                }
            } catch (\Throwable $e) {
                Craft::error('Could not record a Commerce refund: ' . $e->getMessage(), 'spare-change');
            }
        });
    }

    /**
     * The Spare Change options on a line item, or [] if it isn't one of ours.
     *
     * @return array<string,mixed>
     */
    public function optionsFor(\craft\commerce\models\LineItem $lineItem): array
    {
        $options = $lineItem->getOptions()[self::OPTIONS_KEY] ?? [];

        return is_array($options) ? $options : [];
    }

    /**
     * Problems with a donation line item's options, for the line item validator.
     *
     * @return string[]
     */
    public function validateLineItem(\craft\commerce\models\LineItem $lineItem): array
    {
        if (!$lineItem->getPurchasable() instanceof \craft\commerce\elements\Donation) {
            return [];
        }

        $options = $this->optionsFor($lineItem);

        if ($options === []) {
            return [];
        }

        $plugin = Plugin::getInstance();
        $errors = [];
        $form = is_string($options['form'] ?? null) ? $plugin->forms->getFormByHandle($options['form']) : null;

        if (isset($options['form']) && ($form === null || $form->getPaymentMode() !== PaymentMode::Commerce)) {
            $errors[] = Craft::t('spare-change', 'This donation form doesn’t take gifts through the cart.');
        }

        if (isset($options['campaign'])) {
            $campaign = is_scalar($options['campaign']) && ctype_digit((string)$options['campaign'])
                ? Campaign::find()->id((int)$options['campaign'])->one()
                : null;

            if ($campaign === null || !$campaign->getIsAcceptingDonations()) {
                $errors[] = Craft::t('spare-change', 'This campaign isn’t accepting donations.');
            }
        }

        if (isset($options['fund']) && $options['fund'] !== '') {
            $fund = is_string($options['fund']) ? $plugin->funds->getFundByHandle($options['fund']) : null;

            if (!Edition::allowsFunds($plugin->isPro()) || $fund === null || !$fund->enabled || ($form !== null && $form->funds !== [] && !in_array($fund->uid, $form->funds, true))) {
                $errors[] = Craft::t('spare-change', 'Choose a fund this form offers.');
            }
        }

        if ($form !== null) {
            $order = $lineItem->getOrder();
            $currency = $order?->getPaymentCurrency() ?? $form->currency;

            try {
                $amount = Money::toMinor(number_format($lineItem->price, Money::exponent($currency), '.', ''), $currency);
            } catch (\InvalidArgumentException) {
                $amount = 0;
            }

            if ($amount < $form->minAmount) {
                $errors[] = Craft::t('spare-change', 'The minimum donation is {min}.', ['min' => Money::format($form->minAmount, $form->currency)]);
            }

            if ($form->maxAmount > 0 && $amount > $form->maxAmount) {
                $errors[] = Craft::t('spare-change', 'The maximum donation is {max}.', ['max' => Money::format($form->maxAmount, $form->currency)]);
            }
        }

        return $errors;
    }

    /**
     * One ledger donation per donation line item of a paid order. Idempotent.
     *
     * @return int donations recorded by this call
     */
    public function recordOrder(\craft\commerce\elements\Order $order): int
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $recorded = 0;

        foreach ($order->getLineItems() as $lineItem) {
            if (!$lineItem->getPurchasable() instanceof \craft\commerce\elements\Donation || $lineItem->id === null) {
                continue;
            }

            $ref = 'commerce-li-' . $lineItem->id;

            if (Donation::find()->gateway(self::GATEWAY)->transactionRef($ref)->exists()) {
                continue;
            }

            $options = $this->optionsFor($lineItem);
            $currency = strtoupper((string)($order->currency ?: $order->getPaymentCurrency()));
            $total = Money::toMinor(number_format($lineItem->getTotal(), Money::exponent($currency), '.', ''), $currency);

            if ($total <= 0) {
                continue;
            }

            $form = is_string($options['form'] ?? null) ? $plugin->forms->getFormByHandle($options['form']) : null;
            $campaign = isset($options['campaign']) && is_scalar($options['campaign']) && ctype_digit((string)$options['campaign'])
                ? Campaign::find()->id((int)$options['campaign'])->status(null)->one()
                : null;
            $fund = Edition::allowsFunds($plugin->isPro()) && is_string($options['fund'] ?? null) ? $plugin->funds->getFundByHandle($options['fund']) : null;
            $rate = $settings->rateFor($currency) ?? '1';
            $billing = $order->getBillingAddress();
            $tribute = is_array($options['tribute'] ?? null) && Edition::allowsTributes($plugin->isPro()) ? $options['tribute'] : [];
            $tributeType = TributeType::tryFrom((string)($tribute['type'] ?? ''));

            $donation = new Donation([
                'reference' => Donations::newReference(),
                'paymentStatus' => DonationStatus::Pending->value,
                'gateway' => self::GATEWAY,
                'testMode' => $settings->isTestMode(),
                'userId' => $order->getCustomer()?->getIsCredentialed() ? $order->getCustomer()->id : null,
                'campaignId' => $campaign?->id,
                'formUid' => $form?->uid,
                'fundUid' => $fund?->uid,
                'currency' => $currency,
                'amount' => $total,
                'totalAmount' => $total,
                'baseCurrency' => $settings->getBaseCurrency(),
                'baseAmount' => Money::convert($total, $currency, $settings->getBaseCurrency(), $rate),
                'exchangeRate' => $rate,
                'transactionRef' => $ref,
                'paymentRef' => 'order:' . $order->number,
                'commerceOrderId' => $order->id,
                'commerceLineItemId' => $lineItem->id,
                'firstName' => $billing?->firstName ?: null,
                'lastName' => $billing?->lastName ?: null,
                'email' => $order->getEmail(),
                'isAnonymous' => !empty($options['anonymous']),
                'comment' => is_string($options['comment'] ?? null) && $options['comment'] !== '' ? mb_substr($options['comment'], 0, 1000) : null,
                'tributeType' => $tributeType?->value,
                'tributeName' => $tributeType !== null ? (mb_substr(trim((string)($tribute['name'] ?? '')), 0, 255) ?: null) : null,
            ]);

            if ($billing !== null) {
                $donation->setAddress(array_filter([
                    'line1' => (string)$billing->addressLine1,
                    'line2' => (string)$billing->addressLine2,
                    'city' => (string)$billing->locality,
                    'region' => (string)$billing->administrativeArea,
                    'postalCode' => (string)$billing->postalCode,
                    'country' => (string)$billing->countryCode,
                ]));
            }

            try {
                if (!Craft::$app->getElements()->saveElement($donation, false)) {
                    continue;
                }
            } catch (IntegrityException) {
                // Recorded by a concurrent call for the same order.
                continue;
            }

            $outcome = $plugin->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, self::GATEWAY, $donation->testMode, [
                'source' => GatewayEvent::SOURCE_COMMERCE,
                'donationReference' => $donation->reference,
                'transactionRef' => $ref,
                'amount' => $total,
                'currency' => $currency,
                'message' => 'Order ' . $order->reference,
            ]));

            if ($outcome === Ledger::OUTCOME_APPLIED) {
                $recorded++;
            }
        }

        return $recorded;
    }

    /**
     * After a Commerce refund: a fully refunded order refunds its donations; a partial refund is
     * flagged for a person, because Commerce doesn't say which line it came out of.
     */
    public function recordRefund(\craft\commerce\elements\Order $order): void
    {
        $plugin = Plugin::getInstance();
        $donations = Donation::find()->gateway(self::GATEWAY)->commerceOrderId($order->id)->paid()->all();

        foreach ($donations as $donation) {
            if ($order->getTotalPaid() <= 0) {
                $plugin->ledger->apply(GatewayEvent::make(EventType::Refunded, self::GATEWAY, $donation->testMode, [
                    'source' => GatewayEvent::SOURCE_COMMERCE,
                    'donationReference' => $donation->reference,
                    'amount' => $donation->totalAmount,
                    'currency' => $donation->currency,
                ]));
            } else {
                \craft\helpers\Db::update(\justinholtweb\sparechange\records\Table::DONATIONS, [
                    'needsReview' => true,
                    'reviewNote' => Craft::t('spare-change', 'Order {order} was partly refunded. Check whether this donation was part of it.', ['order' => $order->reference]),
                ], ['id' => $donation->id]);
            }
        }
    }
}
