<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways;

/**
 * Stripe's webhook signature scheme, with no SDK.
 *
 * `Stripe-Signature: t=<unix>,v1=<hex>[,v1=<hex>…]`; each `v1` is HMAC-SHA256 over
 * `"<t>.<raw body>"` with the endpoint's signing secret. Every `v1` candidate is tried (Stripe
 * sends two while a secret is being rolled), comparison is constant-time, and the timestamp must
 * be within the tolerance so a captured delivery can't be replayed later.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class StripeSignature
{
    /** Builds a header, for the test suite's fixtures. */
    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * @throws WebhookVerificationException
     */
    public static function verify(string $body, string $header, string $secret, int $tolerance = 300, ?int $now = null): void
    {
        if ($secret === '') {
            throw new WebhookVerificationException('No signing secret.', 403);
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            if ($pair[0] === 't' && ctype_digit($pair[1])) {
                $timestamp = (int)$pair[1];
            } elseif ($pair[0] === 'v1') {
                $signatures[] = $pair[1];
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new WebhookVerificationException('Malformed Stripe-Signature header.');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        $match = false;

        foreach ($signatures as $signature) {
            // Keep looping: the comparison count must not depend on which candidate matched.
            $match = hash_equals($expected, $signature) || $match;
        }

        if (!$match) {
            throw new WebhookVerificationException('Signature does not match.');
        }

        $now ??= time();

        if ($tolerance > 0 && abs($now - $timestamp) > $tolerance) {
            throw new WebhookVerificationException('Signature timestamp is outside the tolerance window.');
        }
    }
}
