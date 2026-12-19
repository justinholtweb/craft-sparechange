<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Enums\EventType;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Services\Ledger;
use JustinHoltWeb\SpareChange\Tests\Support\Fixtures;

beforeEach(function () {
    $this->makeForm();
    $this->campaign = $this->makeCampaign();
    $this->fakeStripeCheckout();
    $this->ledger = $this->plugin()->ledger;
    $this->deliver = function (string $type, array $object): array {
        [$body, $headers] = Fixtures::signedStripe(Fixtures::stripeEvent($type, $object, true, 'evt_chk_'.bin2hex(random_bytes(5))), 'whsec_live_chk');

        return $this->plugin()->webhooks->receive('stripe', $body, $headers);
    };
    $this->charge = fn ($d, int $refunded) => ['id' => 'ch_chk_'.$d->reference, 'object' => 'charge', 'payment_intent' => $d->transactionRef, 'amount' => $d->totalAmount, 'amount_refunded' => $refunded, 'currency' => 'usd', 'refunded' => $refunded >= $d->totalAmount, 'metadata' => []];
    $this->paid = $this->start($this->input($this->campaign, ['amount' => '50.00']));
    $this->pay($this->paid);
    $this->paid = $this->fresh($this->paid);
});

it('records refunds cumulatively and monotonically, netting the totals', function () {
    $raised = fn () => Campaign::find()->id($this->campaign->id)->one()->raisedAmount;
    $receipt = $this->paid->receiptNumber;

    ($this->deliver)('charge.refunded', ($this->charge)($this->paid, 1000));
    $part = $this->fresh($this->paid);
    expect($part->paymentStatus)->toBe('partiallyRefunded')
        ->and($part->refundedAmount)->toBe(1000)
        ->and($part->receiptNumber)->toBe($receipt)
        ->and($raised())->toBe(4000)
        ->and(Donor::find()->id($part->donorId)->one()->lifetimeAmount)->toBe(4000);

    ($this->deliver)('charge.refunded', ($this->charge)($this->paid, 500)); // out of order
    expect($this->fresh($this->paid)->refundedAmount)->toBe(1000);

    ($this->deliver)('charge.refunded', ($this->charge)($this->paid, 5000));
    expect($this->fresh($this->paid)->paymentStatus)->toBe('refunded')->and($raised())->toBe(0);

    $this->ledger->apply(GatewayEvent::make(EventType::Refunded, 'stripe', false, ['donationReference' => $this->paid->reference, 'amount' => 999999, 'currency' => 'USD']));
    expect($this->fresh($this->paid)->refundedAmount)->toBe(5000);
});

it('refunds from the CP through Stripe with an idempotency key, then records it', function () {
    $this->fake->on('POST', '#/v1/refunds$#', fn (string $url, array $o) => ['id' => 're_chk_1', 'object' => 'refund', 'status' => 'succeeded', 'amount' => (int) ($o['form']['amount'] ?? 0), 'currency' => 'usd']);

    $outcome = $this->ledger->refund($this->paid, 1000, null);
    $req = $this->fake->last('#/v1/refunds$#');
    $after = $this->fresh($this->paid);

    expect($outcome)->toBe(Ledger::OUTCOME_APPLIED)
        ->and($req['options']['form']['payment_intent'])->toBe($this->paid->transactionRef)
        ->and($req['options']['headers']['Idempotency-Key'])->toStartWith('sparechange-'.$this->paid->reference.':refund')
        ->and($after->refundedAmount)->toBe(1000)
        ->and($after->paymentStatus)->toBe('partiallyRefunded');
});

it('marks failed payments failed, and a later success still pays', function () {
    $d = $this->start($this->input($this->campaign), ip: '203.0.113.66');
    ($this->deliver)('payment_intent.payment_failed', ['id' => 'pi_chk_fail_'.$d->reference, 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'amount' => $d->totalAmount, 'currency' => 'usd', 'metadata' => ['sparechange_donation' => $d->reference], 'last_payment_error' => ['message' => 'Your card was declined.']]);
    expect($this->fresh($d)->paymentStatus)->toBe('failed');

    $this->pay($d, 'pi_chk_retry_'.$d->reference);
    expect($this->fresh($d)->paymentStatus)->toBe('paid');
});

it('holds a dispute for review, and a lost dispute refunds the gift', function () {
    $ref = $this->paid->transactionRef;
    $this->ledger->apply(GatewayEvent::make(EventType::DisputeOpened, 'stripe', false, ['transactionRef' => $ref, 'message' => 'fraudulent']));
    $opened = $this->fresh($this->paid);
    $this->ledger->apply(GatewayEvent::make(EventType::DisputeClosed, 'stripe', false, ['transactionRef' => $ref, 'message' => 'lost']));
    $closed = $this->fresh($this->paid);

    expect($opened->paymentStatus)->toBe('disputed')
        ->and($opened->needsReview)->toBeTrue()
        ->and($closed->paymentStatus)->toBe('refunded')
        ->and($closed->refundedAmount)->toBe($closed->totalAmount);
});

it('restores a won dispute to paid', function () {
    $ref = $this->paid->transactionRef;
    $this->ledger->apply(GatewayEvent::make(EventType::DisputeOpened, 'stripe', false, ['transactionRef' => $ref]));
    $this->ledger->apply(GatewayEvent::make(EventType::DisputeClosed, 'stripe', false, ['transactionRef' => $ref, 'message' => 'won']));

    expect($this->fresh($this->paid)->paymentStatus)->toBe('paid');
});

describe('spam and abuse', function () {
    beforeEach(fn () => $this->spam = $this->plugin()->spam);

    it('trips the card-testing guard on the third failure from one IP, and only for that IP', function () {
        $ip = $this->spam->ipHash('203.0.113.66');

        foreach ([1, 2, 3] as $i) {
            $d = $this->start($this->input($this->campaign), ip: '203.0.113.66');
            $this->ledger->apply(GatewayEvent::make(EventType::PaymentFailed, 'stripe', false, ['donationReference' => $d->reference]));
        }

        expect($this->spam->isCardTesting($ip))->toBeTrue()
            ->and($this->spam->check([], $ip))->toBe('card testing')
            ->and($this->spam->check([], $this->spam->ipHash('203.0.113.77')))->toBeNull();
    });

    it('refuses the honeypot, a too-fast submission and a forged timestamp', function () {
        $ip = $this->spam->ipHash('203.0.113.10');
        $this->plugin()->getSettings()->minSubmitSeconds = 3;

        expect($this->spam->check(['sc-website' => 'http://spam'], $ip))->toBe('honeypot')
            ->and($this->spam->check(['sc-ts' => $this->spam->timestampValue()], $ip))->toBe('too fast')
            ->and($this->spam->check(['sc-ts' => (string) (time() - 100)], $ip))->toBe('timestamp')
            ->and($this->spam->check(['sc-ts' => $this->spam->timestampValue(time() - 10)], $ip))->toBeNull();
    });

    it('rate-limits starts per IP per hour', function () {
        $ip = $this->spam->ipHash('203.0.113.20');
        $this->plugin()->getSettings()->rateLimit = 2;

        expect($this->spam->check([], $ip))->toBeNull()
            ->and($this->spam->check([], $ip))->toBeNull()
            ->and($this->spam->check([], $ip))->toBe('rate limit');
    });
});

describe('the webhook ledger', function () {
    it('leaves a failed delivery failed with a 500, and the gateway’s retry processes it', function () {
        $d = $this->start($this->input($this->campaign));
        [$body, $headers] = Fixtures::signedStripe(Fixtures::stripeEvent('checkout.session.completed', $this->checkoutSession($d), true, 'evt_chk_fail'), 'whsec_live_chk');

        app()->instance(Ledger::class, new class extends Ledger
        {
            public function apply(GatewayEvent $event): string
            {
                throw new RuntimeException('simulated outage');
            }
        });
        $first = $this->plugin()->webhooks->receive('stripe', $body, $headers);
        app()->forgetInstance(Ledger::class);
        app()->singleton(Ledger::class);

        $status = DB::table(Tables::WEBHOOKS)->where('id', $first['id'])->value('status');
        $again = $this->plugin()->webhooks->receive('stripe', $body, $headers);

        expect($first['status'])->toBe(500)
            ->and($status)->toBe('failed')
            ->and($again['status'])->toBe(200)
            ->and($this->fresh($d)->paymentStatus)->toBe('paid');
    });

    it('can’t be claimed twice', function () {
        $d = $this->start($this->input($this->campaign));
        $r = ($this->deliver)('checkout.session.completed', $this->checkoutSession($d));

        expect($this->plugin()->webhooks->process($r['id'])['message'])->toBe('Already being processed.');
    });

    it('retries rows stuck mid-processing', function () {
        $d = $this->start($this->input($this->campaign));
        [$body, $headers] = Fixtures::signedStripe(Fixtures::stripeEvent('checkout.session.completed', $this->checkoutSession($d), true, 'evt_chk_stuck'), 'whsec_live_chk');
        $id = Sql::insertGetId(Tables::WEBHOOKS, ['gateway' => 'stripe', 'eventId' => 'evt_chk_stuck', 'eventType' => 'checkout.session.completed', 'status' => 'processing', 'payload' => $body, 'dateReceived' => Sql::now(), 'dateUpdated' => Sql::date(new DateTime('-1 hour'))]);

        expect($this->plugin()->webhooks->retry($id))->toBe(1)
            ->and($this->fresh($d)->paymentStatus)->toBe('paid');
    });

    it('prunes old payloads but keeps the row, so a redelivery is still a duplicate', function () {
        $d = $this->start($this->input($this->campaign));
        [$body, $headers] = Fixtures::signedStripe(Fixtures::stripeEvent('checkout.session.completed', $this->checkoutSession($d), true, 'evt_chk_old'), 'whsec_live_chk');
        $r = $this->plugin()->webhooks->receive('stripe', $body, $headers);
        DB::table(Tables::WEBHOOKS)->where('id', $r['id'])->update(['dateReceived' => Sql::date(new DateTime('-400 days'))]);

        expect($this->plugin()->webhooks->prune(90))->toBe(1)
            ->and(DB::table(Tables::WEBHOOKS)->where('id', $r['id'])->value('payload'))->toBeNull()
            ->and($this->plugin()->webhooks->receive('stripe', $body, $headers)['message'])->toBe('Already received.');
    });

    it('runs the plugin’s garbage collection without error', function () {
        $this->plugin()->collectGarbage();
        expect(true)->toBeTrue();
    });
});
