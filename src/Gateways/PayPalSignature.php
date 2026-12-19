<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways;

/**
 * PayPal's webhook signature scheme, verified offline.
 *
 * PayPal signs `"<transmission id>|<transmission time>|<webhook id>|<crc32 of raw body>"` with
 * RSA-SHA256 and says where its certificate lives (`PAYPAL-CERT-URL`). That header is
 * attacker-controlled, so three independent things must hold before the certificate's key is
 * trusted:
 *
 * 1. the URL is `https` on one of PayPal's API hosts exactly (no userinfo, no port), and the fetch
 *    follows **no redirects** — so the bytes really came from PayPal over TLS;
 * 2. the certificate **chains to a trusted CA** (the system bundle; intermediates from the same
 *    PEM are used only as untrusted helpers), so a self-made certificate fails even if it were
 *    somehow served;
 * 3. its subject CN is PayPal's message-verification name and it is inside its validity dates.
 *
 * The default verification mode doesn't use any of this: it asks PayPal's own
 * `verify-webhook-signature` API, which avoids certificate trust altogether. This class is the
 * offline fallback.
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
    public static function verify(string $message, string $signatureBase64, string $certPem, ?int $now = null, ?string $caFile = null): void
    {
        $pems = self::splitPem($certPem);
        $cert = $pems !== [] ? @openssl_x509_read($pems[0]) : false;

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

        self::assertChain($cert, array_slice($pems, 1), $caFile ?? self::systemCaFile());

        $key = openssl_pkey_get_public($cert);
        $signature = base64_decode($signatureBase64, true);

        if ($key === false || $signature === false || $signature === '') {
            throw new WebhookVerificationException('Malformed PayPal signature.');
        }

        if (openssl_verify($message, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new WebhookVerificationException('Signature does not match.');
        }
    }

    /**
     * The certificate must chain to a trusted root. Intermediates shipped in the same PEM help
     * build the chain but are never trusted themselves.
     *
     * @param string[] $intermediates
     * @throws WebhookVerificationException
     */
    public static function assertChain(\OpenSSLCertificate $cert, array $intermediates, ?string $caFile): void
    {
        if ($caFile === null || !is_file($caFile)) {
            throw new WebhookVerificationException('No CA bundle to verify the PayPal certificate against.', 503);
        }

        $untrusted = null;

        if ($intermediates !== []) {
            $untrusted = tempnam(sys_get_temp_dir(), 'scpp');
            file_put_contents((string)$untrusted, implode("\n", $intermediates));
        }

        try {
            $ok = $untrusted !== null
                ? openssl_x509_checkpurpose($cert, X509_PURPOSE_ANY, [$caFile], $untrusted)
                : openssl_x509_checkpurpose($cert, X509_PURPOSE_ANY, [$caFile]);
        } finally {
            if ($untrusted !== null) {
                @unlink($untrusted);
            }
        }

        if ($ok !== true) {
            throw new WebhookVerificationException('PayPal certificate does not chain to a trusted CA.');
        }
    }

    /** The system CA bundle (Composer's CaBundle when present, else OpenSSL's default). */
    public static function systemCaFile(): ?string
    {
        if (class_exists(\Composer\CaBundle\CaBundle::class)) {
            return \Composer\CaBundle\CaBundle::getSystemCaRootBundlePath();
        }

        $file = openssl_get_cert_locations()['default_cert_file'] ?? null;

        return is_string($file) && is_file($file) ? $file : null;
    }

    /**
     * Each certificate in a PEM bundle, leaf first.
     *
     * @return string[]
     */
    public static function splitPem(string $pem): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $m);

        return $m[0];
    }
}
