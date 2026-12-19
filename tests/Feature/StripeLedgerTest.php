<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Gateways\StripeSignature;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Tests\Support\Fixtures;

beforeEach(function () {
    $this->form = $this->makeForm();
    $this->campaign = $this->makeCampaign(['formUid' => $this->form->uid]);
    $this->fakeStripeCheckout();
    $this->webhooks = $this->plugin()->webhooks;
    $this->deliver = function (string $type, array $object, bool $live = true, string $secret = 'whsec_live_chk', ?string $id = null): array {
        [$body, $headers] = Fixtures::signedStripe(Fixtures::stripeEvent($type, $object, $live, $id ?? 'evt_chk_'.bin2hex(random_bytes(5))), $secret);

        return $this->webhooks->receive('stripe', $body, $headers);
    };
    $this->webhookRow = fn (?int $id) => DB::table(Tables::WEBHOOKS)->where('id', $id)->first();
});

it('starts a Checkout gift as a pending donation with a redirect, carrying our reference and an idempotency key', function () {
    $result = $this->plugin()->donations->start($this->input($this->campaign, ['amount' => '50.00']), null, 'ip');
    $d = $this->fresh($result['donation']);
    $req = $this->fake->last('#/v1/checkout/sessions$#');
    $form = $req['options']['form'];
    $headers = $req['options']['headers'];

    expect($d->paymentStatus)->toBe('pending')
        ->and($d->receiptNumber)->toBeNull()
        ->and($d->getIsPaid())->toBeFalse()
        ->and($result['start']->redirectUrl)->toStartWith('https://checkout.stripe.com/')
        ->and($d->paymentRef)->toStartWith('cs_chk_')
        ->and($form['metadata']['sparechange_donation'])->toBe($d->reference)
        ->and($form['payment_intent_data']['metadata']['sparechange_donation'])->toBe($d->reference)
        ->and((int) $form['line_items'][0]['price_data']['unit_amount'])->toBe(5000)
        ->and($form['line_items'][0]['price_data']['currency'])->toBe('usd')
        ->and($headers['Idempotency-Key'])->toBe('sparechange-'.$d->reference.':checkout')
        ->and($headers['Authorization'])->toBe('Bearer sk_live_chk')
        ->and($headers['Stripe-Version'])->toBe('2024-06-20')
        ->and($form['success_url'])->toContain($this->plugin()->receipts->accessKey($d->reference))
        ->and($form['success_url'])->toContain('session_id={CHECKOUT_SESSION_ID}');
});

it('refuses a bad or missing signature, storing nothing and paying nothing', function () {
    $d = $this->start($this->input($this->campaign, ['amount' => '50.00']));
    $event = Fixtures::stripeEvent('checkout.session.completed', $this->checkoutSession($d), true, 'evt_chk_bad');
    [$body, $headers] = Fixtures::signedStripe($event, 'whsec_live_chk');
    $headers['stripe-signature'] = StripeSignature::sign($body, 'whsec_wrong', time());

    expect($this->webhooks->receive('stripe', $body, $headers)['status'])->toBe(400)
        ->and($this->webhooks->receive('stripe', $body, ['content-type' => 'application/json'])['status'])->toBe(400)
        ->and(DB::table(Tables::WEBHOOKS)->where('eventId', 'evt_chk_bad')->exists())->toBeFalse()
        ->and($this->fresh($d)->paymentStatus)->toBe('pending');
});

it('marks the donation paid from a signed webhook, with receipt, donor, totals and timeline', function () {
    $d = $this->start($this->input($this->campaign, ['amount' => '50.00']));
    $r = ($this->deliver)('checkout.session.completed', $this->checkoutSession($d));
    $paid = $this->fresh($d);
    $donor = $paid->getDonor();
    $rows = array_values(array_filter($this->plugin()->ledger->getTimeline((int) $paid->id), fn ($row) => $row['toStatus'] === 'paid'));

    expect($r['status'])->toBe(200)
        ->and($paid->paymentStatus)->toBe('paid')
        ->and($paid->transactionRef)->toBe('pi_chk_'.$d->reference)
        ->and($paid->receiptNumber)->toMatch('/^CHK-\d{4}-\d{5}$/')
        ->and($paid->paidAt)->toBeInstanceOf(DateTime::class)
        ->and($donor?->emailNormalized)->toBe(strtolower((string) $paid->email))
        ->and($donor->donationCount)->toBe(1)
        ->and($donor->lifetimeAmount)->toBe(5000)
        ->and($donor->getGatewayRef('stripe:live'))->toBe('cus_chk_'.$d->reference)
        ->and(Campaign::find()->id($this->campaign->id)->one()->raisedAmount)->toBe(5000)
        ->and((int) $rows[0]['webhookId'])->toBe($r['id'])
        ->and($rows[0]['source'])->toBe('webhook')
        ->and(($this->webhookRow)($r['id'])->status)->toBe('processed');
});

it('answers a redelivery 200 without doing anything twice', function () {
    $d = $this->start($this->input($this->campaign, ['amount' => '50.00']));
    $event = Fixtures::stripeEvent('checkout.session.completed', $this->checkoutSession($d), true, 'evt_chk_once');
    [$body, $headers] = Fixtures::signedStripe($event, 'whsec_live_chk');
    $this->webhooks->receive('stripe', $body, $headers);
    $receipt = $this->fresh($d)->receiptNumber;

    $again = $this->webhooks->receive('stripe', $body, $headers);

    expect($again['status'])->toBe(200)
        ->and($again['message'])->toBe('Already received.')
        ->and($this->fresh($d)->receiptNumber)->toBe($receipt)
        ->and(DB::table(Tables::WEBHOOKS)->where('eventId', 'evt_chk_once')->count())->toBe(1);
});

it('treats a second, different event for the same payment as a duplicate', function () {
    $d = $this->start($this->input($this->campaign, ['amount' => '50.00']));
    ($this->deliver)('checkout.session.completed', $this->checkoutSession($d));
    $receipt = $this->fresh($d)->receiptNumber;

    $r = ($this->deliver)('payment_intent.succeeded', ['id' => 'pi_chk_'.$d->reference, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 5000, 'amount_received' => 5000, 'currency' => 'usd', 'metadata' => ['sparechange_donation' => $d->reference]]);
    $paid = $this->fresh($d);

    expect(($this->webhookRow)($r['id'])->error)->toContain('duplicate')
        ->and($paid->receiptNumber)->toBe($receipt)
        ->and(Donor::find()->id($paid->donorId)->one()->donationCount)->toBe(1);
});

it('is a 403 for a gateway with no signing secret, 404 for an unknown gateway', function () {
    $d = $this->start($this->input($this->campaign));
    [$body, $headers] = Fixtures::signedStripe(Fixtures::stripeEvent('checkout.session.completed', $this->checkoutSession($d), true), 'whsec_live_chk');

    expect($this->webhooks->receive('nope', $body, $headers)['status'])->toBe(404);

    $settings = $this->plugin()->getSettings();
    $settings->stripeWebhookSecret = '';
    $settings->stripeTestWebhookSecret = '';

    expect($this->webhooks->receive('stripe', $body, $headers)['status'])->toBe(403);
});

it('holds an amount mismatch for review instead of paying', function () {
    $d = $this->start($this->input($this->campaign));
    ($this->deliver)('checkout.session.completed', $this->checkoutSession($d, ['amount_total' => 100]));
    $after = $this->fresh($d);

    expect($after->paymentStatus)->toBe('pending')
        ->and($after->needsReview)->toBeTrue()
        ->and((string) $after->reviewNote)->toContain('reported')
        ->and($after->receiptNumber)->toBeNull();
});

it('never lets a test event touch a live donation', function () {
    $d = $this->start($this->input($this->campaign));
    $r = ($this->deliver)('checkout.session.completed', $this->checkoutSession($d), false, 'whsec_test_chk');

    expect($r['status'])->toBe(200)
        ->and($this->fresh($d)->paymentStatus)->toBe('pending')
        // The secret that verified it decides the mode, not the payload's livemode flag.
        ->and(($this->deliver)('checkout.session.completed', $this->checkoutSession($d), true, 'whsec_test_chk')['status'])->toBe(400);
});

describe('the return trip proves nothing on its own', function () {
    it('never looks up a session id that isn’t this donation’s', function () {
        $d = $this->start($this->input($this->campaign));
        $stripe = $this->plugin()->gateways->getGatewayByHandle('stripe');

        expect($stripe->completeReturn($d, ['session_id' => 'cs_chk_someone_else']))->toBe([])
            ->and($this->fake->count('#/v1/checkout/sessions/#'))->toBe(0);
    });

    it('reads this donation’s own session with our key and applies the answer', function () {
        $d = $this->start($this->input($this->campaign));
        $this->fake->on('GET', '#/v1/checkout/sessions/cs_chk_#', fn () => $this->checkoutSession($d));
        $events = $this->plugin()->gateways->getGatewayByHandle('stripe')->completeReturn($d, ['session_id' => $d->paymentRef]);

        expect(array_map(fn ($e) => $this->plugin()->ledger->apply($e), $events))->toBe(['applied'])
            ->and($events[0]->source)->toBe(GatewayEvent::SOURCE_API)
            ->and($this->fresh($d)->paymentStatus)->toBe('paid');
    });

    it('ignores a session whose metadata names another donation', function () {
        $mine = $this->start($this->input($this->campaign));
        $other = $this->start($this->input($this->campaign));
        $this->fake->on('GET', '#/v1/checkout/sessions/#', fn () => $this->checkoutSession($other, ['id' => $mine->paymentRef]));

        expect($this->plugin()->gateways->getGatewayByHandle('stripe')->completeReturn($mine, ['session_id' => $mine->paymentRef]))->toBe([]);
    });
});

describe('receipt numbers', function () {
    it('are sequential, with no gaps from unpaid donations', function () {
        $numbers = [];

        foreach ([1, 2, 3] as $i) {
            $this->start($this->input($this->campaign)); // abandoned: never paid, never numbered
            $d = $this->start($this->input($this->campaign));
            $this->pay($d);
            $numbers[] = (int) substr((string) $this->fresh($d)->receiptNumber, -5);
        }

        expect($numbers[1])->toBe($numbers[0] + 1)->and($numbers[2])->toBe($numbers[1] + 1);
    });

    it('draw test donations from a separate TEST- sequence, scoped per year', function () {
        $receipts = $this->plugin()->receipts;
        $receipts->ensureCounter($receipts->scopeFor(true, new DateTime));

        expect($receipts->nextNumber(true, new DateTime))->toStartWith('TEST-CHK-')
            ->and($receipts->scopeFor(false, new DateTime('2031-06-01')))->toBe('2031')
            ->and($receipts->scopeFor(true, new DateTime('2031-06-01')))->toBe('test-2031');
    });

    it('can’t be shared by two donations (unique index)', function () {
        $a = $this->start($this->input($this->campaign));
        $this->pay($a);
        $b = $this->start($this->input($this->campaign));

        expect(fn () => DB::table(Tables::DONATIONS)->where('id', $b->id)->update(['receiptNumber' => $this->fresh($a)->receiptNumber]))
            ->toThrow(UniqueConstraintViolationException::class);
    });

    it('open a receipt link only with its own key', function () {
        $receipts = $this->plugin()->receipts;
        $ref = $this->start($this->input($this->campaign))->reference;

        expect($receipts->verifyAccess($ref, $receipts->accessKey($ref)))->toBeTrue()
            ->and($receipts->verifyAccess($ref, $receipts->accessKey('aaaaaaaaaaaaaaaa')))->toBeFalse()
            ->and($receipts->verifyAccess($ref, null))->toBeFalse()
            ->and($receipts->verifyAccess($ref, ['x']))->toBeFalse();
    });
});

it('keeps test donations out of every total, numbered from TEST-', function () {
    $this->plugin()->getSettings()->testMode = true;
    $d = $this->start($this->input($this->campaign));
    $this->pay($d, testMode: true);
    $this->plugin()->getSettings()->testMode = false;
    $after = $this->fresh($d);

    expect($after->testMode)->toBeTrue()
        ->and($after->paymentStatus)->toBe('paid')
        ->and($after->receiptNumber)->toStartWith('TEST-')
        ->and(Campaign::find()->id($this->campaign->id)->one()->raisedAmount)->toBe(0);
});

it('stops a second row for the same charge at the database', function () {
    $a = $this->start($this->input($this->campaign));
    $this->pay($a, 'pi_chk_dupe');
    $b = $this->start($this->input($this->campaign));

    expect(fn () => DB::table(Tables::DONATIONS)->where('id', $b->id)->update(['transactionRef' => 'pi_chk_dupe']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('flags a payment reported against another donation’s charge for review', function () {
    $a = $this->start($this->input($this->campaign));
    $this->pay($a, 'pi_chk_taken');
    $b = $this->start($this->input($this->campaign));

    expect($this->pay($b, 'pi_chk_taken'))->toBe('review')
        ->and($this->fresh($b)->paymentStatus)->toBe('pending')
        ->and($this->fresh($b)->needsReview)->toBeTrue();
});

it('lists the paid donation in Donation queries by status', function () {
    $d = $this->start($this->input($this->campaign));
    $this->pay($d);

    expect(Donation::find()->status('paid')->id($d->id)->exists())->toBeTrue()
        ->and(Donation::find()->paid()->id($d->id)->exists())->toBeTrue()
        ->and(Donation::find()->status('pending')->id($d->id)->exists())->toBeFalse();
});
