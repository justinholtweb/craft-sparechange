<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\enums\DonationStatus;
use justinholtweb\sparechange\enums\Frequency;
use justinholtweb\sparechange\enums\PaymentMode;
use justinholtweb\sparechange\enums\TributeType;
use justinholtweb\sparechange\events\StartDonationEvent;
use justinholtweb\sparechange\gateways\GatewayInterface;
use justinholtweb\sparechange\helpers\Money;
use justinholtweb\sparechange\models\DonationForm;
use justinholtweb\sparechange\models\Edition;
use justinholtweb\sparechange\models\PaymentContext;
use justinholtweb\sparechange\models\PaymentStart;
use justinholtweb\sparechange\models\Subscription;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

/**
 * Turning a public form submission into a pending donation and a gateway hand-off.
 *
 * **The trust boundary.** Everything in `$input` came from a stranger. The form is looked up by
 * handle and everything is checked against *it*: the amount must be one of its levels or a custom
 * amount inside its range, the frequency, currency and fund must be ones it offers *in this
 * edition*, the gateway must be enabled, configured and allowed by the form. A Pro-only value
 * posted to a Lite site is ignored, not honoured.
 *
 * Nothing here marks anything paid. The donation is `pending` until the ledger hears otherwise.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Donations extends Component
{
    // Constants
    // =========================================================================

    /** @event StartDonationEvent Before a pending donation is created; cancel to refuse it. */
    public const EVENT_BEFORE_START = 'beforeStart';

    // Public Methods
    // =========================================================================

    public static function newReference(): string
    {
        return StringHelper::randomStringWithChars('abcdefghijkmnpqrstuvwxyz23456789', 16);
    }

    public function getDonationByReference(string $reference): ?Donation
    {
        return $reference !== '' ? Donation::find()->reference($reference)->one() : null;
    }

    /**
     * Validates a submission and builds the donation, without saving or calling a gateway.
     *
     * @param array<string,mixed> $input
     * @return array{0:?Donation,1:array<string,string>,2:?DonationForm,3:?GatewayInterface} donation, errors (field => message), form, gateway
     */
    public function build(array $input, ?User $user = null): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $isPro = $plugin->isPro();
        $errors = [];

        // Form and campaign
        $campaign = null;

        if (isset($input['campaign']) && is_scalar($input['campaign']) && ctype_digit((string)$input['campaign'])) {
            $campaign = Campaign::find()->id((int)$input['campaign'])->one();

            if ($campaign === null || !$campaign->getIsAcceptingDonations()) {
                return [null, ['campaign' => Craft::t('spare-change', 'This campaign isn’t accepting donations.')], null, null];
            }

            // A fundraiser page belongs to the programme only in Pro.
            if ($campaign->parentId !== null && !Edition::allowsFundraisers($isPro)) {
                $campaign = $campaign->getParent();
            }
        }

        $form = is_string($input['form'] ?? null) ? $plugin->forms->getFormByHandle($input['form']) : null;
        $form ??= $campaign?->getForm();

        if ($form === null) {
            return [null, ['form' => Craft::t('spare-change', 'This donation form doesn’t exist.')], null, null];
        }

        if ($form->getPaymentMode() === PaymentMode::Commerce) {
            return [null, ['form' => Craft::t('spare-change', 'This form takes donations through the cart.')], $form, null];
        }

        // Frequency
        $frequencies = $form->getFrequencies($isPro);
        $frequency = Frequency::tryFrom((string)($input['frequency'] ?? '')) ?? $frequencies[0];

        if (!in_array($frequency, $frequencies, true)) {
            $frequency = Frequency::Once;
        }

        // Currency
        $currencies = $form->getCurrencies($isPro, $settings);
        $currency = Money::isCurrency($input['currency'] ?? null) ? strtoupper((string)$input['currency']) : $currencies[0];

        if (!in_array($currency, $currencies, true)) {
            $errors['currency'] = Craft::t('spare-change', 'Choose a currency this form accepts.');
            $currency = $currencies[0];
        }

        // Amount: a level, or a custom amount inside the form's range
        $amount = $this->resolveAmount($input, $form, $currency, $errors);

        // Gateway
        $gateways = $plugin->gateways->getAvailableGateways($form, $frequency->isRecurring());
        $gatewayHandle = is_string($input['gateway'] ?? null) ? $input['gateway'] : ($gateways[0] ?? null)?->getHandle();
        $gateway = null;

        foreach ($gateways as $candidate) {
            if ($candidate->getHandle() === $gatewayHandle) {
                $gateway = $candidate;
            }
        }

        if ($gateway === null) {
            $errors['gateway'] = $gateways === []
                ? Craft::t('spare-change', 'Donations aren’t set up yet.')
                : Craft::t('spare-change', 'Choose a way to pay.');
        }

        // Donor details
        $email = trim((string)($input['email'] ?? ''));
        $firstName = trim((string)($input['firstName'] ?? ''));
        $lastName = trim((string)($input['lastName'] ?? ''));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 255) {
            $errors['email'] = Craft::t('spare-change', 'Enter a valid email address.');
        }

        if ($firstName === '') {
            $errors['firstName'] = Craft::t('spare-change', 'Enter your first name.');
        }

        // Gift Aid (Pro): GBP only, and needs a home address.
        $giftAid = Edition::allowsGiftAid($isPro) && $settings->giftAidEnabled && $form->giftAid && $currency === 'GBP' && !empty($input['giftAid']);

        $address = $this->cleanAddress($input['address'] ?? null);

        if (($form->askAddress || $giftAid) && (($address['line1'] ?? '') === '' || ($address['postalCode'] ?? '') === '')) {
            $errors['address'] = $giftAid
                ? Craft::t('spare-change', 'Gift Aid needs your home address and postcode.')
                : Craft::t('spare-change', 'Enter your address.');
        }

        // Fees (Pro)
        $fee = 0;

        if ($amount !== null && $gateway !== null && Edition::allowsFeeRecovery($isPro) && $form->feeRecovery !== DonationForm::FEES_OFF) {
            $cover = $form->feeRecovery === DonationForm::FEES_ALWAYS || !empty($input['coverFees']);

            if ($cover) {
                [$bp, $fixed] = $gateway->getFeeRate();
                $fee = Money::grossUpFee($amount, $bp, $fixed);
            }
        }

        // Fund (Pro): one the form offers, else the form's default.
        $fundUid = null;

        if (Edition::allowsFunds($isPro)) {
            $fundHandle = is_string($input['fund'] ?? null) ? $input['fund'] : '';
            $fund = $fundHandle !== '' ? $plugin->funds->getFundByHandle($fundHandle) : null;

            if ($fund !== null && $fund->enabled && in_array($fund->uid, $form->funds, true)) {
                $fundUid = $fund->uid;
            } elseif ($fundHandle !== '' && $form->funds !== []) {
                $errors['fund'] = Craft::t('spare-change', 'Choose a fund this form offers.');
            } elseif ($form->defaultFund !== '' && $plugin->funds->getFundByUid($form->defaultFund) !== null) {
                $fundUid = $form->defaultFund;
            }
        }

        // Tribute (Pro)
        $tribute = [];

        if (Edition::allowsTributes($isPro) && $form->tributes && is_array($input['tribute'] ?? null)) {
            $tribute = $this->cleanTribute($input['tribute'], $errors);
        }

        if ($amount === null || $errors !== []) {
            return [null, $errors, $form, $gateway];
        }

        $rate = $settings->rateFor($currency);

        if ($rate === null) {
            return [null, ['currency' => Craft::t('spare-change', 'Choose a currency this form accepts.')], $form, $gateway];
        }

        $donation = new Donation([
            'reference' => self::newReference(),
            'paymentStatus' => DonationStatus::Pending->value,
            'gateway' => (string)$gateway?->getHandle(),
            'testMode' => $settings->isTestMode(),
            'userId' => $user?->id,
            'campaignId' => $campaign?->id,
            'formUid' => $form->uid,
            'fundUid' => $fundUid,
            'frequency' => $frequency->value,
            'currency' => $currency,
            'amount' => $amount,
            'feeAmount' => $fee,
            'totalAmount' => $amount + $fee,
            'baseCurrency' => $settings->getBaseCurrency(),
            'baseAmount' => Money::convert($amount, $currency, $settings->getBaseCurrency(), $rate),
            'exchangeRate' => $rate,
            'firstName' => mb_substr($firstName, 0, 255),
            'lastName' => mb_substr($lastName, 0, 255),
            'email' => $email,
            'phone' => $form->askPhone ? (mb_substr(trim((string)($input['phone'] ?? '')), 0, 64) ?: null) : null,
            'isAnonymous' => $form->allowAnonymous && !empty($input['anonymous']),
            'comment' => $form->allowComment ? (mb_substr(trim((string)($input['comment'] ?? '')), 0, 1000) ?: null) : null,
            'giftAid' => $giftAid,
        ] + $tribute);

        if ($address !== [] && ($form->askAddress || $giftAid)) {
            $donation->setAddress($address);
        }

        return [$donation, [], $form, $gateway];
    }

    /**
     * Validates, saves the pending donation (and subscription), and asks the gateway where to send
     * the donor.
     *
     * @param array<string,mixed> $input
     * @return array{donation:?Donation,start:?PaymentStart,errors:array<string,string>}
     */
    public function start(array $input, ?User $user, string $ipHash, ?string $cancelUrl = null): array
    {
        [$donation, $errors, $form, $gateway] = $this->build($input, $user);

        if ($donation === null || $gateway === null || $form === null) {
            return ['donation' => null, 'start' => null, 'errors' => $errors ?: ['form' => Craft::t('spare-change', 'Something went wrong. Please try again.')]];
        }

        $donation->ipHash = $ipHash;

        $event = new StartDonationEvent(['donation' => $donation]);
        $this->trigger(self::EVENT_BEFORE_START, $event);

        if (!$event->isValid) {
            return ['donation' => null, 'start' => null, 'errors' => ['form' => $event->error ?? Craft::t('spare-change', 'This donation can’t be accepted.')]];
        }

        $plugin = Plugin::getInstance();
        $subscription = null;

        if ($donation->getFrequency()->isRecurring()) {
            $subscription = $plugin->subscriptions->create(new Subscription([
                'gateway' => $donation->gateway,
                'testMode' => $donation->testMode,
                'campaignId' => $donation->campaignId,
                'formUid' => $donation->formUid,
                'fundUid' => $donation->fundUid,
                'frequency' => $donation->frequency,
                'currency' => $donation->currency,
                'amount' => $donation->amount,
                'feeAmount' => $donation->feeAmount,
                'totalAmount' => $donation->totalAmount,
            ]));
            $donation->subscriptionId = $subscription->id;
        }

        if (!Craft::$app->getElements()->saveElement($donation)) {
            return ['donation' => null, 'start' => null, 'errors' => array_map(static fn(array $e) => (string)reset($e), $donation->getErrors())];
        }

        if ($subscription !== null) {
            $plugin->subscriptions->update((int)$subscription->id, ['initialDonationId' => $donation->id]);
            $subscription->initialDonationId = $donation->id;
        }

        $plugin->ledger->log((int)$donation->id, 'created', null, DonationStatus::Pending->value, 'donor', null, $user?->id, $donation->totalAmount);

        $context = new PaymentContext(
            returnUrl: $plugin->receipts->receiptUrl($donation, ['sc' => 1]),
            cancelUrl: $this->safeCancelUrl($cancelUrl, $donation),
            description: $this->describe($donation),
            testMode: $donation->testMode,
        );

        try {
            $start = $subscription !== null
                ? $gateway->startSubscription($donation, $subscription, $context)
                : $gateway->startPayment($donation, $context);
        } catch (\Throwable $e) {
            Craft::error("Could not start a {$gateway->getHandle()} payment for {$donation->reference}: {$e->getMessage()}", 'spare-change');
            \craft\helpers\Db::update(Table::DONATIONS, ['paymentStatus' => DonationStatus::Failed->value], ['id' => $donation->id, 'paymentStatus' => DonationStatus::Pending->value]);
            $plugin->ledger->log((int)$donation->id, 'start.failed', DonationStatus::Pending->value, DonationStatus::Failed->value, 'system', null, null, null, $e->getMessage());

            return ['donation' => $donation, 'start' => null, 'errors' => ['gateway' => Craft::t('spare-change', 'We couldn’t reach the payment provider. Please try again in a moment.')]];
        }

        if ($start->paymentRef !== null) {
            \craft\helpers\Db::update(Table::DONATIONS, ['paymentRef' => $start->paymentRef], ['id' => $donation->id, 'paymentRef' => null]);
            $donation->paymentRef = $start->paymentRef;
        }

        if ($subscription !== null && $start->subscriptionRef !== null) {
            $plugin->subscriptions->update((int)$subscription->id, ['gatewaySubscriptionRef' => $start->subscriptionRef]);
        }

        if ($gateway->isOffline()) {
            $plugin->notifications->pledgeReceived($donation);
        }

        return ['donation' => $donation, 'start' => $start, 'errors' => []];
    }

    /**
     * A gift staff record by hand (a cheque, cash at an event), marked received in one step.
     *
     * @param array<string,mixed> $attributes
     */
    public function createManual(array $attributes, User $user, bool $markReceived = true): Donation
    {
        $settings = Plugin::getInstance()->getSettings();
        $currency = Money::isCurrency($attributes['currency'] ?? null) ? strtoupper((string)$attributes['currency']) : $settings->getBaseCurrency();
        $amount = Money::toMinor((string)($attributes['amount'] ?? '0'), $currency);
        $rate = $settings->rateFor($currency);

        if ($amount <= 0) {
            throw new \InvalidArgumentException(Craft::t('spare-change', 'Enter an amount greater than zero.'));
        }

        if ($rate === null) {
            throw new \InvalidArgumentException(Craft::t('spare-change', 'There’s no exchange rate for {currency}.', ['currency' => $currency]));
        }

        $donation = new Donation([
            'reference' => self::newReference(),
            'paymentStatus' => DonationStatus::Pending->value,
            'gateway' => 'offline',
            'testMode' => (bool)($attributes['testMode'] ?? false),
            'campaignId' => isset($attributes['campaignId']) && $attributes['campaignId'] !== '' ? (int)$attributes['campaignId'] : null,
            'fundUid' => ($attributes['fundUid'] ?? '') !== '' ? (string)$attributes['fundUid'] : null,
            'currency' => $currency,
            'amount' => $amount,
            'totalAmount' => $amount,
            'baseCurrency' => $settings->getBaseCurrency(),
            'baseAmount' => Money::convert($amount, $currency, $settings->getBaseCurrency(), $rate),
            'exchangeRate' => $rate,
            'firstName' => trim((string)($attributes['firstName'] ?? '')) ?: null,
            'lastName' => trim((string)($attributes['lastName'] ?? '')) ?: null,
            'email' => trim((string)($attributes['email'] ?? '')) ?: null,
            'comment' => trim((string)($attributes['comment'] ?? '')) ?: null,
            'isAnonymous' => !empty($attributes['isAnonymous']),
        ]);

        if (!Craft::$app->getElements()->saveElement($donation)) {
            throw new \InvalidArgumentException(implode(' ', $donation->getFirstErrors()));
        }

        Plugin::getInstance()->ledger->log((int)$donation->id, 'created', null, DonationStatus::Pending->value, 'staff', null, $user->id, $amount, 'Entered by hand');

        if ($markReceived) {
            Plugin::getInstance()->ledger->markReceived($donation, $user, (string)($attributes['note'] ?? ''));
        }

        return Donation::find()->id($donation->id)->one() ?? $donation;
    }

    /** What the donor sees at the gateway and on their statement. */
    public function describe(Donation $donation): string
    {
        $settings = Plugin::getInstance()->getSettings();
        $org = trim($settings->organizationName) !== '' ? trim($settings->organizationName) : Craft::$app->getSystemName();
        $campaign = $donation->getCampaign();

        return $campaign !== null
            ? Craft::t('spare-change', 'Donation to {org}: {campaign}', ['org' => $org, 'campaign' => $campaign->title])
            : Craft::t('spare-change', 'Donation to {org}', ['org' => $org]);
    }

    // Private Methods
    // =========================================================================

    /**
     * @param array<string,string> $errors
     */
    private function resolveAmount(array $input, DonationForm $form, string $currency, array &$errors): ?int
    {
        $settings = Plugin::getInstance()->getSettings();
        $custom = trim((string)($input['customAmount'] ?? ''));
        $chosen = trim((string)($input['amount'] ?? ''));

        try {
            if ($custom !== '') {
                if (!$form->allowCustomAmount) {
                    $errors['amount'] = Craft::t('spare-change', 'Choose one of the amounts.');

                    return null;
                }

                $amount = Money::toMinor($custom, $currency);
                [$min, $max] = $this->range($form, $currency);

                if ($amount < $min) {
                    $errors['amount'] = Craft::t('spare-change', 'The minimum donation is {min}.', ['min' => Money::format($min, $currency)]);

                    return null;
                }

                if ($max > 0 && $amount > $max) {
                    $errors['amount'] = Craft::t('spare-change', 'The maximum donation is {max}.', ['max' => Money::format($max, $currency)]);

                    return null;
                }

                return $amount;
            }

            if ($chosen === '') {
                $errors['amount'] = Craft::t('spare-change', 'Choose an amount.');

                return null;
            }

            $amount = Money::toMinor($chosen, $currency);

            foreach ($form->getLevels($currency, $settings) as $level) {
                if ($level['amount'] === $amount) {
                    return $amount;
                }
            }

            // Not a level: acceptable only as a custom amount within range.
            if ($form->allowCustomAmount) {
                return $this->resolveAmount(['customAmount' => $chosen], $form, $currency, $errors);
            }

            $errors['amount'] = Craft::t('spare-change', 'Choose one of the amounts.');

            return null;
        } catch (\InvalidArgumentException) {
            $errors['amount'] = Craft::t('spare-change', 'Enter an amount like 25 or 25.00.');

            return null;
        }
    }

    /**
     * The form's min/max converted into `$currency`.
     *
     * @return array{0:int,1:int}
     */
    private function range(DonationForm $form, string $currency): array
    {
        if ($currency === strtoupper($form->currency)) {
            return [max(1, $form->minAmount), $form->maxAmount];
        }

        $settings = Plugin::getInstance()->getSettings();
        $from = $settings->rateFor($form->currency) ?? '1';
        $to = $settings->rateFor($currency) ?? '1';
        $rate = (string)((float)$from / (float)$to);

        return [
            max(1, Money::convert($form->minAmount, $form->currency, $currency, $rate)),
            $form->maxAmount > 0 ? Money::convert($form->maxAmount, $form->currency, $currency, $rate) : 0,
        ];
    }

    /** @return array<string,string> */
    private function cleanAddress(mixed $address): array
    {
        if (!is_array($address)) {
            return [];
        }

        $clean = [];

        foreach (['line1', 'line2', 'city', 'region', 'postalCode', 'country'] as $key) {
            $value = trim((string)(is_scalar($address[$key] ?? null) ? $address[$key] : ''));

            if ($value !== '') {
                $clean[$key] = mb_substr($value, 0, 255);
            }
        }

        return $clean;
    }

    /**
     * @param array<string,string> $errors
     * @return array<string,string|null>
     */
    private function cleanTribute(array $tribute, array &$errors): array
    {
        $type = TributeType::tryFrom((string)($tribute['type'] ?? ''));
        $name = trim((string)($tribute['name'] ?? ''));

        if ($type === null || $name === '') {
            return [];
        }

        $recipientEmail = trim((string)($tribute['recipientEmail'] ?? ''));

        if ($recipientEmail !== '' && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
            $errors['tribute'] = Craft::t('spare-change', 'Enter a valid email address for the person to notify.');

            return [];
        }

        return [
            'tributeType' => $type->value,
            'tributeName' => mb_substr($name, 0, 255),
            'tributeRecipientName' => mb_substr(trim((string)($tribute['recipientName'] ?? '')), 0, 255) ?: null,
            'tributeRecipientEmail' => $recipientEmail ?: null,
            'tributeMessage' => mb_substr(trim((string)($tribute['message'] ?? '')), 0, 1000) ?: null,
        ];
    }

    /** A cancel URL on this site, or the campaign page, or the home page. Never another host. */
    private function safeCancelUrl(?string $url, Donation $donation): string
    {
        if (is_string($url) && $url !== '') {
            $host = parse_url($url, PHP_URL_HOST);
            $siteHost = parse_url(UrlHelper::siteUrl(), PHP_URL_HOST);

            if ((str_starts_with($url, '/') && !str_starts_with($url, '//')) || ($host !== null && $host === $siteHost)) {
                return UrlHelper::siteUrl(ltrim((string)parse_url($url, PHP_URL_PATH), '/'));
            }
        }

        return $donation->getCampaign()?->getUrl() ?? UrlHelper::siteUrl();
    }
}
