<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Gateways\Http\HttpResponse;
use JustinHoltWeb\SpareChange\Gateways\PayPalSignature;
use JustinHoltWeb\SpareChange\Models\Settings;
use JustinHoltWeb\SpareChange\Tests\Support\Fixtures;

beforeEach(function () {
    $this->makeForm();
    $this->campaign = $this->makeCampaign();
    $this->webhooks = $this->plugin()->webhooks;

    $this->ca = Fixtures::paypalCa();
    $this->cert = Fixtures::paypalCert(PayPalSignature::CERT_CN, 30, $this->ca);
    $this->plugin()->gateways->getGatewayByHandle('paypal')->caFile = $this->ca['file'];
    $this->certUrl = 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-chk-'.bin2hex(random_bytes(4));
    $this->fake->on('GET', '#^'.preg_quote($this->certUrl, '#').'$#', fn () => new HttpResponse(200, $this->cert['cert']));

    $this->fake->on('POST', '#/v1/oauth2/token$#', ['access_token' => 'A21-chk-token', 'token_type' => 'Bearer', 'expires_in' => 32400]);
    $this->fake->on('POST', '#/v2/checkout/orders$#', function () {
        $id = 'CHK'.strtoupper(bin2hex(random_bytes(7)));

        return ['id' => $id, 'status' => 'CREATED', 'links' => [['rel' => 'approve', 'href' => 'https://www.paypal.com/checkoutnow?token='.$id]]];
    });

    $this->result = $this->plugin()->donations->start($this->input($this->campaign, ['gateway' => 'paypal', 'amount' => '50.00']), null, 'ip');
    $this->pp = $this->fresh($this->result['donation']);
    $this->captureId = 'CAPCHK'.strtoupper(bin2hex(random_bytes(4)));
    $this->fake->on('POST', '#/v2/checkout/orders/[^/]+/capture$#', fn () => [
        'id' => $this->pp->paymentRef, 'status' => 'COMPLETED', 'payer' => ['email_address' => $this->pp->email],
        'purchase_units' => [['reference_id' => $this->pp->reference, 'custom_id' => $this->pp->reference, 'payments' => ['captures' => [['id' => $this->captureId, 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '50.00'], 'custom_id' => $this->pp->reference]]]]],
    ]);
    $this->event = Fixtures::paypalEvent('PAYMENT.CAPTURE.COMPLETED', [
        'id' => $this->captureId, 'status' => 'COMPLETED', 'custom_id' => $this->pp->reference,
        'amount' => ['currency_code' => 'USD', 'value' => '50.00'],
        'supplementary_data' => ['related_ids' => ['order_id' => $this->pp->paymentRef]],
    ], 'WH-CHK-'.bin2hex(random_bytes(4)));
    $this->send = function (array $event, string $webhookId = 'WH-LIVE-CHK', ?string $certUrl = null, $key = null): array {
        [$body, $headers] = Fixtures::signedPayPal($event, $webhookId, $key ?? $this->cert['key'], $certUrl ?? $this->certUrl);

        return $this->webhooks->receive('paypal', $body, $headers) + ['headers' => $headers];
    };
    $this->renamed = function (string $prefix): array {
        $event = $this->event;
        $event['id'] = $prefix.bin2hex(random_bytes(4));

        return $event;
    };
});

afterEach(fn () => @unlink($this->ca['file']));

it('creates an order with our reference and a decimal amount, using our client credentials', function () {
    $body = json_decode($this->fake->last('#/v2/checkout/orders$#')['options']['body'], true);
    $unit = $body['purchase_units'][0];

    expect($this->result['start']->redirectUrl)->toStartWith('https://www.paypal.com/checkoutnow')
        ->and($this->pp->paymentRef)->toStartWith('CHK')
        ->and($unit['custom_id'])->toBe($this->pp->reference)
        ->and($unit['amount']['value'])->toBe('50.00')
        ->and($unit['amount']['currency_code'])->toBe('USD')
        ->and($body['intent'])->toBe('CAPTURE')
        ->and($this->fake->last('#/v1/oauth2/token$#')['options']['auth'])->toBe(['pp_live_id_chk', 'pp_live_secret_chk']);
});

it('captures only this donation’s order on return, read from PayPal’s `token` (Craft 6) or 5.x’s `paypalToken`', function () {
    $paypal = $this->plugin()->gateways->getGatewayByHandle('paypal');

    expect($paypal->completeReturn($this->pp, ['token' => 'NOTTHISORDER123']))->toBe([])
        ->and($this->fake->count('#/capture$#'))->toBe(0);

    $outcomes = array_map(fn ($e) => $this->plugin()->ledger->apply($e), $paypal->completeReturn($this->pp, ['token' => $this->pp->paymentRef, 'PayerID' => 'X']));
    $after = $this->fresh($this->pp);

    expect($outcomes)->toBe(['applied'])
        ->and($after->paymentStatus)->toBe('paid')
        ->and($after->transactionRef)->toBe($this->captureId);
});

describe('certificate verification', function () {
    it('accepts the signed capture webhook (a duplicate after the return) and caches the certificate', function () {
        $paypal = $this->plugin()->gateways->getGatewayByHandle('paypal');
        array_map(fn ($e) => $this->plugin()->ledger->apply($e), $paypal->completeReturn($this->pp, ['token' => $this->pp->paymentRef]));

        $r = ($this->send)($this->event);
        ($this->send)(($this->renamed)('WH-CHK-2-'));

        expect($r['status'])->toBe(200)
            ->and(DB::table(Tables::WEBHOOKS)->where('id', $r['id'])->value('error'))->toContain('duplicate')
            ->and(Donation::find()->gateway('paypal')->transactionRef($this->captureId)->count())->toBe(1)
            ->and($this->fake->count('#'.preg_quote($this->certUrl, '#').'#'))->toBe(1);
    });

    it('pays from the webhook alone', function () {
        expect(($this->send)($this->event)['status'])->toBe(200)
            ->and($this->fresh($this->pp)->paymentStatus)->toBe('paid');
    });

    it('refuses a certificate off PayPal’s hosts before fetching anything', function () {
        $before = count($this->fake->requests);
        $r = ($this->send)($this->event, certUrl: 'https://evil.example/cert.pem');

        expect($r['status'])->toBe(400)->and(count($this->fake->requests))->toBe($before);
    });

    it('refuses an event signed for another webhook id', function () {
        expect(($this->send)($this->event, 'WH-SOMEONE-ELSE')['status'])->toBe(400);
    });

    it('treats a sandbox-signed event as a test event', function () {
        $r = ($this->send)(($this->renamed)('WH-CHK-SB-'), 'WH-SANDBOX-CHK');

        expect((bool) DB::table(Tables::WEBHOOKS)->where('id', $r['id'])->value('testMode'))->toBeTrue()
            ->and($this->fresh($this->pp)->paymentStatus)->toBe('pending');
    });

    it('refuses a certificate URL that redirects, even carrying a certificate', function () {
        $url = 'https://api.paypal.com/v1/notifications/certs/CERT-chk-redirect';
        $this->fake->on('GET', '#'.preg_quote($url, '#').'#', fn () => new HttpResponse(302, $this->cert['cert'], ['location' => 'https://evil.example/cert.pem']));

        expect(($this->send)(($this->renamed)('WH-CHK-R-'), certUrl: $url)['status'])->toBe(400);
    });

    it('refuses an event signed with a self-made “PayPal” certificate served from a PayPal URL', function () {
        $forged = Fixtures::paypalCert();
        $url = 'https://api.paypal.com/v1/notifications/certs/CERT-chk-forged';
        $this->fake->on('GET', '#'.preg_quote($url, '#').'#', fn () => new HttpResponse(200, $forged['cert']));

        expect(($this->send)(($this->renamed)('WH-CHK-F-'), certUrl: $url, key: $forged['key'])['status'])->toBe(400);
    });
});

describe('API verification (the default)', function () {
    beforeEach(function () {
        $this->plugin()->getSettings()->paypalWebhookVerification = Settings::PAYPAL_VERIFY_API;
        $this->answer = 'SUCCESS';
        $this->fake->on('POST', '#/v1/notifications/verify-webhook-signature$#', function (string $url, array $o) {
            if ($this->answer === 'DOWN') {
                return new HttpResponse(500, '{"name":"INTERNAL_SERVICE_ERROR"}');
            }

            $body = json_decode($o['body'] ?? '{}', true);

            return ['verification_status' => ($body['webhook_id'] ?? '') === 'WH-LIVE-CHK' ? $this->answer : 'FAILURE'];
        });
    });

    it('asks PayPal with the webhook id and fetches no certificate', function () {
        $event = ($this->renamed)('WH-CHK-API-');
        $r = ($this->send)($event, certUrl: 'https://api.paypal.com/v1/notifications/certs/CERT-chk-never');
        $req = json_decode($this->fake->last('#verify-webhook-signature$#')['options']['body'], true);

        expect($r['status'])->toBe(200)
            ->and($req['webhook_id'])->toBe('WH-LIVE-CHK')
            ->and($req['transmission_id'])->toBe($r['headers']['paypal-transmission-id'])
            ->and($req['webhook_event']['id'])->toBe($event['id'])
            ->and($this->fake->count('#CERT-chk-never#'))->toBe(0);
    });

    it('refuses a FAILURE answer and stores nothing', function () {
        $this->answer = 'FAILURE';
        $event = ($this->renamed)('WH-CHK-API-F-');

        expect(($this->send)($event)['status'])->toBe(400)
            ->and(DB::table(Tables::WEBHOOKS)->where('eventId', $event['id'])->exists())->toBeFalse();
    });

    it('answers 503 when PayPal is unreachable, never accepting', function () {
        $this->answer = 'DOWN';
        $event = ($this->renamed)('WH-CHK-API-D-');

        expect(($this->send)($event)['status'])->toBe(503)
            ->and(DB::table(Tables::WEBHOOKS)->where('eventId', $event['id'])->exists())->toBeFalse();
    });

    it('refuses a certificate URL off PayPal’s hosts before asking PayPal', function () {
        expect(($this->send)(($this->renamed)('WH-CHK-API-H-'), certUrl: 'https://evil.example/c.pem')['status'])->toBe(400)
            ->and($this->fake->count('#verify-webhook-signature$#'))->toBe(0);
    });
});

it('creates a plan and subscription for a monthly gift; the first sale pays it, the second is a renewal, cancellation is final', function () {
    $this->fake->on('POST', '#/v1/catalogs/products$#', ['id' => 'PROD-CHK1']);
    $this->fake->on('POST', '#/v1/billing/plans$#', ['id' => 'P-CHK1']);
    $this->fake->on('POST', '#/v1/billing/subscriptions$#', fn () => ['id' => 'I-CHK'.strtoupper(bin2hex(random_bytes(5))), 'status' => 'APPROVAL_PENDING', 'links' => [['rel' => 'approve', 'href' => 'https://www.paypal.com/webapps/billing/subscriptions?ba_token=BA-CHK']]]);

    $result = $this->plugin()->donations->start($this->input($this->campaign, ['gateway' => 'paypal', 'amount' => '25.00', 'frequency' => 'monthly']), null, 'ip');
    $initial = $this->fresh($result['donation']);
    $sub = $this->plugin()->subscriptions->getById((int) $initial->subscriptionId);
    $cycle = json_decode($this->fake->last('#/v1/billing/plans$#')['options']['body'], true)['billing_cycles'][0];

    expect($result['start']->redirectUrl)->toContain('ba_token')
        ->and($sub->gatewaySubscriptionRef)->toStartWith('I-CHK')
        ->and($cycle['frequency']['interval_unit'])->toBe('MONTH')
        ->and($cycle['pricing_scheme']['fixed_price']['value'])->toBe('25.00');

    $sale = fn (string $id) => ['id' => $id, 'state' => 'completed', 'billing_agreement_id' => $sub->gatewaySubscriptionRef, 'amount' => ['total' => '25.00', 'currency' => 'USD']];
    ($this->send)(Fixtures::paypalEvent('PAYMENT.SALE.COMPLETED', $sale('SALE-CHK-1')));
    ($this->send)(Fixtures::paypalEvent('PAYMENT.SALE.COMPLETED', $sale('SALE-CHK-2')));
    $renewals = Donation::find()->subscriptionId($sub->id)->isRenewal()->all();

    expect($this->fresh($initial)->paymentStatus)->toBe('paid')
        ->and($this->fresh($initial)->transactionRef)->toBe('SALE-CHK-1')
        ->and($renewals)->toHaveCount(1)
        ->and($renewals[0]->transactionRef)->toBe('SALE-CHK-2');

    ($this->send)(Fixtures::paypalEvent('BILLING.SUBSCRIPTION.CANCELLED', ['id' => $sub->gatewaySubscriptionRef, 'status' => 'CANCELLED', 'custom_id' => $initial->reference.':'.$sub->reference]));
    ($this->send)(Fixtures::paypalEvent('BILLING.SUBSCRIPTION.ACTIVATED', ['id' => $sub->gatewaySubscriptionRef, 'status' => 'ACTIVE', 'custom_id' => $initial->reference.':'.$sub->reference]));

    expect($this->plugin()->subscriptions->getById((int) $sub->id)->status)->toBe('cancelled');
});
