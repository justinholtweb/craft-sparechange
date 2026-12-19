<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Tests\Support;

use JustinHoltWeb\SpareChange\Gateways\PayPalSignature;
use JustinHoltWeb\SpareChange\Gateways\StripeSignature;
use OpenSSLAsymmetricKey;

/**
 * Webhook fixtures in the gateways' real payload shapes, signed with test secrets: Stripe with
 * HMAC-SHA256 as Stripe signs, PayPal with an RSA key and a certificate from a throwaway CA.
 */
final class Fixtures
{
    /**
     * @param  array<string,mixed>  $object
     * @return array<string,mixed>
     */
    public static function stripeEvent(string $type, array $object, bool $livemode, ?string $id = null): array
    {
        return [
            'id' => $id ?? 'evt_'.bin2hex(random_bytes(10)),
            'object' => 'event',
            'api_version' => '2024-06-20',
            'created' => time(),
            'livemode' => $livemode,
            'type' => $type,
            'data' => ['object' => $object],
        ];
    }

    /**
     * @param  array<string,mixed>  $event
     * @return array{0:string,1:array<string,string>}
     */
    public static function signedStripe(array $event, string $secret, ?int $timestamp = null): array
    {
        $body = (string) json_encode($event, JSON_UNESCAPED_SLASHES);

        return [$body, ['stripe-signature' => StripeSignature::sign($body, $secret, $timestamp ?? time()), 'content-type' => 'application/json']];
    }

    /**
     * @param  array<string,mixed>  $resource
     * @return array<string,mixed>
     */
    public static function paypalEvent(string $type, array $resource, ?string $id = null): array
    {
        return [
            'id' => $id ?? 'WH-'.strtoupper(bin2hex(random_bytes(8))),
            'event_version' => '1.0',
            'create_time' => gmdate('Y-m-d\TH:i:s\Z'),
            'resource_type' => 'capture',
            'event_type' => $type,
            'summary' => $type,
            'resource' => $resource,
        ];
    }

    /** @return array{key:OpenSSLAsymmetricKey,cert:string,file:string} */
    public static function paypalCa(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $config = (string) tempnam(sys_get_temp_dir(), 'scca');
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[v3_ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n");
        $csr = openssl_csr_new(['commonName' => 'Spare Change Test Root CA'], $key, ['digest_alg' => 'sha256', 'config' => $config]);
        $x509 = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'v3_ca'], random_int(1, PHP_INT_MAX));
        openssl_x509_export($x509, $pem);
        $file = tempnam(sys_get_temp_dir(), 'scca').'.pem';
        file_put_contents($file, $pem);
        @unlink($config);

        return ['key' => $key, 'cert' => $pem, 'file' => $file];
    }

    /**
     * @param  array{key:OpenSSLAsymmetricKey,cert:string,file:string}|null  $ca
     * @return array{key:OpenSSLAsymmetricKey,cert:string}
     */
    public static function paypalCert(string $cn = PayPalSignature::CERT_CN, int $days = 30, ?array $ca = null): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => $cn, 'organizationName' => 'PayPal, Inc.', 'countryName' => 'US'], $key, ['digest_alg' => 'sha256']);
        $x509 = openssl_csr_sign($csr, $ca['cert'] ?? null, $ca['key'] ?? $key, $days, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        openssl_x509_export($x509, $pem);

        return ['key' => $key, 'cert' => $pem];
    }

    /**
     * @param  array<string,mixed>  $event
     * @return array{0:string,1:array<string,string>}
     */
    public static function signedPayPal(array $event, string $webhookId, OpenSSLAsymmetricKey $key, string $certUrl): array
    {
        $body = (string) json_encode($event, JSON_UNESCAPED_SLASHES);
        $transmissionId = bin2hex(random_bytes(16));
        $time = gmdate('Y-m-d\TH:i:s\Z');
        openssl_sign(PayPalSignature::message($transmissionId, $time, $webhookId, $body), $signature, $key, OPENSSL_ALGO_SHA256);

        return [$body, [
            'paypal-transmission-id' => $transmissionId,
            'paypal-transmission-time' => $time,
            'paypal-transmission-sig' => base64_encode($signature),
            'paypal-cert-url' => $certUrl,
            'paypal-auth-algo' => 'SHA256withRSA',
            'content-type' => 'application/json',
        ]];
    }
}
