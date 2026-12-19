<?php

declare(strict_types=1);

use JustinHoltWeb\SpareChange\Gateways\PayPalSignature;
use JustinHoltWeb\SpareChange\Gateways\StripeSignature;
use JustinHoltWeb\SpareChange\Gateways\WebhookVerificationException;
use JustinHoltWeb\SpareChange\Support\Signing;
use JustinHoltWeb\SpareChange\Tests\Support\Fixtures;

describe('Stripe', function () {
    it('verifies a correct signature', function () {
        $body = '{"id":"evt_1"}';
        StripeSignature::verify($body, StripeSignature::sign($body, 'whsec_x', time()), 'whsec_x');
        expect(true)->toBeTrue();
    });

    it('refuses a tampered body with a 400', function () {
        $header = StripeSignature::sign('{"amount":100}', 'whsec_x', time());

        try {
            StripeSignature::verify('{"amount":999}', $header, 'whsec_x');
            $this->fail('accepted');
        } catch (WebhookVerificationException $e) {
            expect($e->httpStatus)->toBe(400);
        }
    });

    it('refuses a signature older than the tolerance (replay)', function () {
        expect(fn () => StripeSignature::verify('{}', StripeSignature::sign('{}', 'whsec_x', time() - 600), 'whsec_x', 300))
            ->toThrow(WebhookVerificationException::class);
    });

    it('accepts any of several v1 signatures (secret rotation)', function () {
        $t = time();
        $header = 't='.$t.',v1='.hash_hmac('sha256', "$t.{}", 'old').',v1='.hash_hmac('sha256', "$t.{}", 'whsec_new');
        StripeSignature::verify('{}', $header, 'whsec_new');
        expect(true)->toBeTrue();
    });

    it('answers a missing secret with 403, never a skipped check', function () {
        try {
            StripeSignature::verify('{}', 't=1,v1=00', '');
            $this->fail('accepted');
        } catch (WebhookVerificationException $e) {
            expect($e->httpStatus)->toBe(403);
        }
    });

    it('refuses a malformed header', function () {
        expect(fn () => StripeSignature::verify('{}', 'garbage', 'whsec_x'))->toThrow(WebhookVerificationException::class);
    });
});

describe('PayPal', function () {
    beforeEach(function () {
        $this->ca = Fixtures::paypalCa();
        $this->cert = Fixtures::paypalCert(PayPalSignature::CERT_CN, 30, $this->ca);
    });

    afterEach(fn () => @unlink($this->ca['file']));

    $sign = function (array $cert, string $message): string {
        openssl_sign($message, $sig, $cert['key'], OPENSSL_ALGO_SHA256);

        return base64_encode($sig);
    };

    it('builds the message as id|time|webhookId|crc32', function () {
        expect(PayPalSignature::message('a', 'b', 'c', 'xyz'))->toBe('a|b|c|'.sprintf('%u', crc32('xyz')));
    });

    it('fetches certificates only from PayPal hosts over HTTPS', function () {
        expect(PayPalSignature::isAllowedCertUrl('https://api.paypal.com/v1/notifications/certs/X'))->toBeTrue()
            ->and(PayPalSignature::isAllowedCertUrl('https://api-m.sandbox.paypal.com/v1/notifications/certs/X'))->toBeTrue()
            ->and(PayPalSignature::isAllowedCertUrl('http://api.paypal.com/x'))->toBeFalse()
            ->and(PayPalSignature::isAllowedCertUrl('https://api.paypal.com.evil.test/x'))->toBeFalse()
            ->and(PayPalSignature::isAllowedCertUrl('https://evil.test/api.paypal.com'))->toBeFalse()
            ->and(PayPalSignature::isAllowedCertUrl('https://api.paypal.com:8443/x'))->toBeFalse();
    });

    it('verifies a signature from a CA-issued certificate', function () use ($sign) {
        $message = PayPalSignature::message('t1', '2026-01-01T00:00:00Z', 'WH-X', '{}');
        PayPalSignature::verify($message, $sign($this->cert, $message), $this->cert['cert'], null, $this->ca['file']);
        expect(true)->toBeTrue();
    });

    it('refuses a self-signed certificate with PayPal’s name (no trusted chain)', function () use ($sign) {
        $forged = Fixtures::paypalCert();
        $message = PayPalSignature::message('t1', 'x', 'WH-X', '{}');

        expect(fn () => PayPalSignature::verify($message, $sign($forged, $message), $forged['cert'], null, $this->ca['file']))
            ->toThrow(WebhookVerificationException::class, 'trusted CA');
    });

    it('trusts nothing without a CA bundle', function () use ($sign) {
        $message = PayPalSignature::message('t1', 'x', 'WH-X', '{}');

        expect(fn () => PayPalSignature::verify($message, $sign($this->cert, $message), $this->cert['cert'], null, '/nonexistent/ca.pem'))
            ->toThrow(WebhookVerificationException::class);
    });

    it('refuses a signature over a different body', function () use ($sign) {
        $sig = $sign($this->cert, PayPalSignature::message('t1', 'x', 'WH-X', '{"a":1}'));

        expect(fn () => PayPalSignature::verify(PayPalSignature::message('t1', 'x', 'WH-X', '{"a":2}'), $sig, $this->cert['cert'], null, $this->ca['file']))
            ->toThrow(WebhookVerificationException::class);
    });

    it('refuses a CA-issued certificate for another subject, even with a matching signature', function () use ($sign) {
        $other = Fixtures::paypalCert('attacker.example', 30, $this->ca);
        $message = PayPalSignature::message('t1', 'x', 'WH-X', '{}');

        expect(fn () => PayPalSignature::verify($message, $sign($other, $message), $other['cert'], null, $this->ca['file']))
            ->toThrow(WebhookVerificationException::class);
    });

    it('refuses an expired certificate', function () use ($sign) {
        $message = PayPalSignature::message('t1', 'x', 'WH-X', '{}');

        expect(fn () => PayPalSignature::verify($message, $sign($this->cert, $message), $this->cert['cert'], time() + 400 * 86400, $this->ca['file']))
            ->toThrow(WebhookVerificationException::class);
    });
});

describe('Donor link signing', function () {
    it('verifies its own signature and refuses another', function () {
        $sig = Signing::sign('receipt:abc');

        expect(Signing::verify('receipt:abc', $sig))->toBeTrue()
            ->and(Signing::verify('receipt:abd', $sig))->toBeFalse()
            ->and(Signing::verify('receipt:abc', null))->toBeFalse()
            ->and(Signing::verify('receipt:abc', ['x']))->toBeFalse();
    });

    it('still verifies a link signed with a key now in app.previous_keys (a Craft 5 securityKey)', function () {
        $oldKey = 'craft5-security-key-chk';
        $oldLink = substr(hash_hmac('sha256', 'receipt:abc', $oldKey), 0, 32);

        expect(Signing::verify('receipt:abc', $oldLink))->toBeFalse();

        config(['app.previous_keys' => [$oldKey]]);

        expect(Signing::verify('receipt:abc', $oldLink))->toBeTrue()
            ->and(Signing::sign('receipt:abc'))->not->toBe($oldLink);
    });
});
