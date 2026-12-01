<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\gateways;

/**
 * PayPal's webhook signature scheme, verified offline.
 *
 * PayPal signs `"<transmission id>|<transmission time>|<webhook id>|<crc32 of raw body>"` with
 * RSA-SHA256 and says where its certificate lives (`PAYPAL-CERT-URL`). The certificate is only
 * fetched from PayPal's own API hosts over HTTPS — a header naming anywhere else is refused
 * before any request is made, which is what stops an attacker pointing us at a certificate they
 * made themselves. The certificate's subject and validity dates are checked before its key is
 * used.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class PayPalSignature
{
    /** Hosts a certificate URL may name. */
    public const CERT_HOSTS = ['api.paypal.com', 'api-m.paypal.com', 'api.sandbox.paypal.com', 'api-m.sandbox.paypal.com'];

    /** The subject common name PayPal's message-verification certificate carries. */
    public const CERT_CN = 'messageverificationcerts.paypal.com';

    public static function message(string $transmissionId, string $transmissionTime, string $webhookId, string $body): string
    {
        return $transmissionId . '|' . $transmissionTime . '|' . $webhookId . '|' . sprintf('%u', crc32($body));
    }

    /** Whether a certificate URL is one we are prepared to fetch. */
    public static function isAllowedCertUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && in_array(strtolower($parts['host'] ?? ''), self::CERT_HOSTS, true)
            && !isset($parts['user'], $parts['pass'])
            && !isset($parts['port']);
    }

    /**
     * @throws WebhookVerificationException
     */
    public static function verify(string $message, string $signatureBase64, string $certPem, ?int $now = null): void
    {
        $cert = @openssl_x509_read($certPem);

        if ($cert === false) {
            throw new WebhookVerificationException('PayPal certificate could not be read.');
        }

        $info = openssl_x509_parse($cert) ?: [];
        $now ??= time();

        if (($info['subject']['CN'] ?? null) !== self::CERT_CN) {
            throw new WebhookVerificationException('PayPal certificate has the wrong subject.');
        }

        if (($info['validFrom_time_t'] ?? PHP_INT_MAX) > $now || ($info['validTo_time_t'] ?? 0) < $now) {
            throw new WebhookVerificationException('PayPal certificate is not currently valid.');
        }

        $key = openssl_pkey_get_public($cert);
        $signature = base64_decode($signatureBase64, true);

        if ($key === false || $signature === false || $signature === '') {
            throw new WebhookVerificationException('Malformed PayPal signature.');
        }

        if (openssl_verify($message, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new WebhookVerificationException('Signature does not match.');
        }
    }
}
