<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Tests\Support;

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Enums\EventType;
use JustinHoltWeb\SpareChange\Models\DonationForm;
use JustinHoltWeb\SpareChange\Models\Fund;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Plugin;
use RuntimeException;

/** Fixture builders shared by the feature tests. */
trait SpareChangeHelpers
{
    private int $donorSeq = 0;

    protected function plugin(): Plugin
    {
        return Plugin::getInstance();
    }

    /** @return array{0:Fund,1:Fund} */
    protected function makeFunds(): array
    {
        $a = new Fund(['name' => 'chk General', 'handle' => 'chkGeneral']);
        $b = new Fund(['name' => 'chk Scholarships', 'handle' => 'chkScholarships']);
        $this->plugin()->funds->register($a);
        $this->plugin()->funds->register($b);

        return [$a, $b];
    }

    /** The checks' "chkForm": levels 25/50, custom 5–10000, once/monthly/yearly, EUR+GBP, fees, tributes, two funds, Gift Aid. */
    protected function makeForm(array $over = []): DonationForm
    {
        [$a, $b] = $this->makeFunds();

        $form = new DonationForm($over + [
            'name' => 'chk Form',
            'handle' => 'chkForm',
            'currency' => 'USD',
            'currencies' => ['EUR', 'GBP'],
            'levels' => [['amount' => 2500, 'label' => ''], ['amount' => 5000, 'label' => 'Popular']],
            'defaultAmount' => 2500,
            'allowCustomAmount' => true,
            'minAmount' => 500,
            'maxAmount' => 1000000,
            'frequencies' => ['once', 'monthly', 'yearly'],
            'feeRecovery' => DonationForm::FEES_OPTIONAL,
            'tributes' => true,
            'funds' => [$a->uid, $b->uid],
            'defaultFund' => $a->uid,
            'giftAid' => true,
        ]);
        $this->plugin()->forms->register($form);

        return $form;
    }

    protected function makeCampaign(array $over = []): Campaign
    {
        $campaign = new Campaign($over + [
            'title' => 'chk Clean Water',
            'slug' => 'chk-clean-water',
            'goalType' => 'amount',
            'goalAmount' => 100000,
            'allowFundraisers' => true,
            'approveFundraisers' => true,
        ]);

        if (! Elements::saveElement($campaign)) {
            throw new RuntimeException('Campaign: '.json_encode($campaign->errors()->getMessages()));
        }

        return $campaign;
    }

    protected function makeUser(string $email, array $over = []): User
    {
        $user = new User($over + ['username' => 'chk-'.bin2hex(random_bytes(4)), 'email' => $email, 'firstName' => 'Chk']);
        Elements::saveElement($user, false);

        return $user;
    }

    /** @return array<string,mixed> */
    protected function input(?Campaign $campaign, array $over = []): array
    {
        $this->donorSeq++;

        return $over + array_filter([
            'form' => 'chkForm',
            'campaign' => $campaign ? (string) $campaign->id : null,
            'amount' => '25.00',
            'firstName' => 'Chk',
            'lastName' => "Donor{$this->donorSeq}",
            'email' => "chk-donor{$this->donorSeq}@example.test",
            'gateway' => 'stripe',
        ], static fn ($v) => $v !== null);
    }

    /** Starts a gift through the service and reads the stored row back. */
    protected function start(array $input, ?User $user = null, string $ip = '203.0.113.10'): Donation
    {
        $result = $this->plugin()->donations->start($input, $user, $this->plugin()->spam->ipHash($ip));

        if ($result['donation'] === null) {
            throw new RuntimeException('Start: '.json_encode($result['errors']));
        }

        return $this->fresh($result['donation']);
    }

    protected function fresh(Donation $donation): Donation
    {
        return Donation::find()->id($donation->id)->one() ?? throw new RuntimeException('gone');
    }

    /** Applies a proven payment, as a verified gateway event would. */
    protected function pay(Donation $donation, ?string $transactionRef = null, bool $testMode = false): string
    {
        return $this->plugin()->ledger->apply(GatewayEvent::make(EventType::PaymentSucceeded, $donation->gateway, $testMode, [
            'donationReference' => $donation->reference,
            'transactionRef' => $transactionRef ?? 'pi_chk_'.$donation->reference,
            'amount' => $donation->totalAmount,
            'currency' => $donation->currency,
        ]));
    }

    /** Stripe Checkout session creation answered by the fake. */
    protected function fakeStripeCheckout(): void
    {
        $this->fake->on('POST', '#/v1/checkout/sessions$#', function (string $url, array $options) {
            $id = 'cs_chk_'.bin2hex(random_bytes(6));

            return ['id' => $id, 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/'.$id, 'metadata' => $options['form']['metadata'] ?? []];
        });
    }

    /** @return array<string,mixed> A completed Checkout session for a donation. */
    protected function checkoutSession(Donation $d, array $over = []): array
    {
        return $over + [
            'id' => $d->paymentRef,
            'object' => 'checkout.session',
            'mode' => 'payment',
            'status' => 'complete',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_chk_'.$d->reference,
            'amount_total' => $d->totalAmount,
            'currency' => strtolower($d->currency),
            'client_reference_id' => $d->reference,
            'customer' => 'cus_chk_'.$d->reference,
            'metadata' => ['sparechange_donation' => $d->reference],
        ];
    }
}
