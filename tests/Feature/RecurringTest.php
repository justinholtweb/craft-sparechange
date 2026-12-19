<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Models\Settings;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Services\Donations;
use JustinHoltWeb\SpareChange\Tests\Support\Fixtures;

beforeEach(function () {
    $this->makeForm();
    $this->campaign = $this->makeCampaign();
    $this->subs = $this->plugin()->subscriptions;
    $this->deliver = function (string $type, array $object): array {
        [$body, $headers] = Fixtures::signedStripe(Fixtures::stripeEvent($type, $object, true, 'evt_chk_'.bin2hex(random_bytes(5))), 'whsec_live_chk');

        return $this->plugin()->webhooks->receive('stripe', $body, $headers);
    };
});

describe('Stripe Payment Element subscriptions', function () {
    beforeEach(function () {
        $this->plugin()->getSettings()->stripeMode = Settings::STRIPE_ELEMENTS;
        $this->fake->on('POST', '#/v1/customers$#', ['id' => 'cus_chk_recurring', 'object' => 'customer']);
        $this->fake->on('POST', '#/v1/products$#', ['id' => 'prod_chk_1', 'object' => 'product']);
        $this->fake->on('POST', '#/v1/subscriptions$#', fn (string $url, array $o) => [
            'id' => 'sub_chk_'.bin2hex(random_bytes(4)), 'object' => 'subscription', 'status' => 'incomplete', 'metadata' => $o['form']['metadata'],
            'latest_invoice' => ['id' => 'in_chk_first', 'payment_intent' => ['id' => 'pi_chk_first', 'client_secret' => 'pi_chk_first_secret_x']],
        ]);

        $this->result = $this->plugin()->donations->start($this->input($this->campaign, ['amount' => '25.00', 'frequency' => 'monthly', 'coverFees' => '1']), null, 'ip');
        $this->initial = $this->fresh($this->result['donation']);
        $this->sub = $this->subs->getById((int) $this->initial->subscriptionId);
        $this->invoice = fn (string $id, string $reason) => [
            'id' => $id, 'object' => 'invoice', 'status' => 'paid', 'billing_reason' => $reason,
            'subscription' => $this->sub->gatewaySubscriptionRef, 'customer' => 'cus_chk_recurring', 'customer_email' => $this->initial->email,
            'amount_paid' => $this->sub->totalAmount, 'amount_due' => $this->sub->totalAmount, 'currency' => 'usd',
            'subscription_details' => ['metadata' => ['sparechange_donation' => $this->initial->reference, 'sparechange_subscription' => $this->sub->reference]],
            'lines' => ['data' => [['period' => ['start' => time(), 'end' => time() + 30 * 86400]]]],
        ];
    });

    it('returns a client secret and mirrors a pending, linked subscription with fees on every payment', function () {
        $f = $this->fake->last('#/v1/subscriptions$#')['options']['form'];

        expect($this->result['start']->clientSecret)->toBe('pi_chk_first_secret_x')
            ->and($this->result['start']->redirectUrl)->toBeNull()
            ->and($this->sub->status)->toBe('pending')
            ->and($this->sub->gatewaySubscriptionRef)->toStartWith('sub_chk_')
            ->and($this->sub->initialDonationId)->toBe($this->initial->id)
            ->and($this->sub->feeAmount)->toBeGreaterThan(0)
            ->and($this->sub->totalAmount)->toBe($this->sub->amount + $this->sub->feeAmount)
            ->and($this->initial->totalAmount)->toBe($this->sub->totalAmount)
            ->and($this->initial->paymentStatus)->toBe('pending')
            ->and($f['items'][0]['price_data']['recurring']['interval'])->toBe('month')
            ->and((int) $f['items'][0]['price_data']['unit_amount'])->toBe($this->sub->totalAmount)
            ->and($f['metadata']['sparechange_donation'])->toBe($this->initial->reference)
            ->and($f['metadata']['sparechange_subscription'])->toBe($this->sub->reference)
            ->and($f['payment_behavior'])->toBe('default_incomplete');
    });

    it('pays the initial donation from the first invoice, then inserts each renewal once', function () {
        ($this->deliver)('invoice.paid', ($this->invoice)('in_chk_first', 'subscription_create'));
        $initial = $this->fresh($this->initial);
        $active = $this->subs->getById((int) $this->sub->id);

        expect($initial->paymentStatus)->toBe('paid')
            ->and(Donation::find()->subscriptionId($this->sub->id)->count())->toBe(1)
            ->and($active->status)->toBe('active')
            ->and($active->nextPaymentAt)->not->toBeNull()
            ->and($active->startedAt)->not->toBeNull()
            ->and($active->donorId)->toBe($initial->donorId);

        ($this->deliver)('invoice.paid', ($this->invoice)('in_chk_second', 'subscription_cycle'));
        ($this->deliver)('invoice.payment_succeeded', ($this->invoice)('in_chk_second', 'subscription_cycle'));
        $renewals = Donation::find()->subscriptionId($this->sub->id)->isRenewal()->all();

        expect($renewals)->toHaveCount(1)
            ->and($renewals[0]->paymentStatus)->toBe('paid')
            ->and($renewals[0]->transactionRef)->toBe('in_chk_second')
            ->and($renewals[0]->receiptNumber)->not->toBe($initial->receiptNumber)
            ->and($renewals[0]->donorId)->toBe($initial->donorId)
            ->and($renewals[0]->campaignId)->toBe($this->campaign->id)
            ->and($renewals[0]->amount)->toBe($this->sub->amount)
            ->and($renewals[0]->feeAmount)->toBe($this->sub->feeAmount)
            ->and($this->subs->getById((int) $this->sub->id)->renewalCount)->toBe(1);
    });

    it('stops a duplicate renewal at the unique index', function () {
        ($this->deliver)('invoice.paid', ($this->invoice)('in_chk_first', 'subscription_create'));
        ($this->deliver)('invoice.paid', ($this->invoice)('in_chk_second', 'subscription_cycle'));

        $dup = new Donation([
            'reference' => Donations::newReference(), 'gateway' => 'stripe', 'currency' => 'USD', 'baseCurrency' => 'USD',
            'amount' => 1, 'totalAmount' => 1, 'transactionRef' => 'in_chk_second', 'email' => 'chk-dup@example.test',
        ]);

        expect(fn () => Elements::saveElement($dup, false))
            ->toThrow(UniqueConstraintViolationException::class);
    });

    it('goes past due on a failed renewal, and a cancellation is terminal', function () {
        ($this->deliver)('invoice.paid', ($this->invoice)('in_chk_first', 'subscription_create'));
        ($this->deliver)('invoice.payment_failed', ($this->invoice)('in_chk_third', 'subscription_cycle'));
        $pastDue = $this->subs->getById((int) $this->sub->id);

        $object = fn (string $status) => ['id' => $this->sub->gatewaySubscriptionRef, 'object' => 'subscription', 'status' => $status, 'customer' => 'cus_chk_recurring', 'metadata' => ['sparechange_donation' => $this->initial->reference, 'sparechange_subscription' => $this->sub->reference], 'current_period_end' => time() + 86400];
        ($this->deliver)('customer.subscription.deleted', $object('canceled'));
        ($this->deliver)('customer.subscription.updated', $object('active'));

        expect($pastDue->status)->toBe('pastDue')
            ->and($pastDue->failureCount)->toBe(1)
            ->and($this->subs->getById((int) $this->sub->id)->status)->toBe('cancelled');
    });
});

describe('Stripe Checkout subscriptions', function () {
    beforeEach(function () {
        $this->fakeStripeCheckout();
        $this->result = $this->plugin()->donations->start($this->input($this->campaign, ['amount' => '50.00', 'frequency' => 'yearly']), null, 'ip');
        $this->initial = $this->fresh($this->result['donation']);
        $this->sub = $this->subs->getById((int) $this->initial->subscriptionId);
        $this->stripeSub = 'sub_chk_checkout';
        $this->invoice = fn (string $id, string $reason) => [
            'id' => $id, 'object' => 'invoice', 'billing_reason' => $reason, 'customer' => 'cus_chk_c',
            'amount_paid' => $this->sub->totalAmount, 'currency' => 'usd',
            // The newer API shape: subscription details under `parent`.
            'parent' => ['subscription_details' => ['subscription' => $this->stripeSub, 'metadata' => ['sparechange_donation' => $this->initial->reference, 'sparechange_subscription' => $this->sub->reference]]],
            'lines' => ['data' => [['period' => ['end' => time() + 365 * 86400]]]],
        ];
    });

    it('redirects in subscription mode and links the subscription only when Stripe reports it', function () {
        $f = $this->fake->last('#/v1/checkout/sessions$#')['options']['form'];

        expect($this->result['start']->redirectUrl)->toStartWith('https://checkout.stripe.com/')
            ->and($this->sub->gatewaySubscriptionRef)->toBeNull()
            ->and($f['mode'])->toBe('subscription')
            ->and($f['line_items'][0]['price_data']['recurring']['interval'])->toBe('year')
            ->and($f['subscription_data']['metadata'])->toHaveKey('sparechange_subscription');
    });

    it('pays from invoice.paid arriving before checkout.session.completed, which then adds nothing', function () {
        ($this->deliver)('invoice.paid', ($this->invoice)('in_chk_c1', 'subscription_create'));

        expect($this->fresh($this->initial)->paymentStatus)->toBe('paid')
            ->and($this->subs->getById((int) $this->sub->id)->gatewaySubscriptionRef)->toBe($this->stripeSub);

        ($this->deliver)('checkout.session.completed', ['id' => $this->initial->paymentRef, 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete', 'payment_status' => 'paid', 'subscription' => $this->stripeSub, 'metadata' => ['sparechange_donation' => $this->initial->reference, 'sparechange_subscription' => $this->sub->reference]]);

        expect(Donation::find()->subscriptionId($this->sub->id)->count())->toBe(1);
    });

    it('still records renewals after a downgrade to Lite', function () {
        ($this->deliver)('invoice.paid', ($this->invoice)('in_chk_c1', 'subscription_create'));
        $this->plugin()->edition = Plugin::EDITION_LITE;
        ($this->deliver)('invoice.paid', ($this->invoice)('in_chk_c2', 'subscription_cycle'));

        expect(Donation::find()->subscriptionId($this->sub->id)->isRenewal()->paid()->count())->toBe(1);
    });

    it('cancels from the CP by asking Stripe and applying its answer', function () {
        ($this->deliver)('invoice.paid', ($this->invoice)('in_chk_c1', 'subscription_create'));
        $this->fake->on('DELETE', '#/v1/subscriptions/#', fn () => ['id' => $this->stripeSub, 'object' => 'subscription', 'status' => 'canceled', 'metadata' => []]);

        $this->subs->cancel($this->subs->getById((int) $this->sub->id));

        expect($this->fake->last('#/v1/subscriptions/#')['method'])->toBe('DELETE')
            ->and($this->subs->getById((int) $this->sub->id)->status)->toBe('cancelled');
    });
});

it('counts only live subscriptions in monthly recurring revenue', function () {
    expect($this->subs->getMonthlyRecurring())->toBe(0)
        ->and(DB::table(Tables::SUBSCRIPTIONS)->count())->toBe(0);
});
