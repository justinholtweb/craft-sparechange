<?php
/**
 * Test doubles and fixture builders for the gateway layer.
 *
 * The harness has no outbound network, and the suite must never call a real payment API, so every
 * gateway request goes through FakeTransport: routes answer with canned Stripe/PayPal responses and
 * every request is recorded so the checks can assert what *would* have been sent.
 *
 * Webhook fixtures are the gateways' real payload shapes, signed with test secrets — Stripe with
 * HMAC-SHA256 exactly as Stripe signs, PayPal with an RSA key and a self-signed certificate made
 * per run, carrying PayPal's subject name and served from an allowed PayPal host by the fake.
 */

use justinholtweb\sparechange\gateways\http\HttpResponse;
use justinholtweb\sparechange\gateways\http\TransportInterface;
use justinholtweb\sparechange\gateways\PayPalSignature;
use justinholtweb\sparechange\gateways\StripeSignature;

class FakeTransport implements TransportInterface
{
    /** @var array<int,array{method:string,url:string,options:array}> */
    public array $requests = [];

    /** @var array<int,array{0:string,1:string,2:callable}> */
    private array $routes = [];

    /**
     * Answers requests matching `$method` and the regex `$pattern` (later routes win).
     *
     * @param callable|array $response (string $url, array $options): HttpResponse|array, or a JSON body
     */
    public function on(string $method, string $pattern, callable|array $response, int $status = 200): void
    {
        $this->routes[] = [$method, $pattern, is_callable($response)
            ? $response
            : static fn() => new HttpResponse($status, json_encode($response)), ];
    }

    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        foreach (array_reverse($this->routes) as [$m, $pattern, $handler]) {
            if ($m === $method && preg_match($pattern, $url)) {
                $result = $handler($url, $options);

                return $result instanceof HttpResponse ? $result : new HttpResponse(200, json_encode($result));
            }
        }

        return new HttpResponse(404, json_encode(['error' => ['message' => "No fake route for $method $url"]]));
    }

    /** The last request whose URL matches. */
    public function last(string $pattern): ?array
    {
        foreach (array_reverse($this->requests) as $request) {
            if (preg_match($pattern, $request['url'])) {
                return $request;
            }
        }

        return null;
    }

    public function count(string $pattern): int
    {
        return count(array_filter($this->requests, static fn(array $r) => (bool)preg_match($pattern, $r['url'])));
    }

    public function reset(): void
    {
        $this->requests = [];
    }
}

/** A Stripe event envelope. */
function stripeEvent(string $type, array $object, bool $livemode, ?string $id = null): array
{
    return [
        'id' => $id ?? 'evt_' . bin2hex(random_bytes(10)),
        'object' => 'event',
        'api_version' => '2024-06-20',
        'created' => time(),
        'livemode' => $livemode,
        'type' => $type,
        'data' => ['object' => $object],
    ];
}

/**
 * Signed Stripe delivery: [body, headers].
 *
 * @return array{0:string,1:array<string,string>}
 */
function signedStripe(array $event, string $secret, ?int $timestamp = null): array
{
    $body = json_encode($event, JSON_UNESCAPED_SLASHES);

    return [$body, ['stripe-signature' => StripeSignature::sign($body, $secret, $timestamp ?? time()), 'content-type' => 'application/json']];
}

/** A PayPal event envelope. */
function paypalEvent(string $type, array $resource, ?string $id = null): array
{
    return [
        'id' => $id ?? 'WH-' . strtoupper(bin2hex(random_bytes(8))),
        'event_version' => '1.0',
        'create_time' => gmdate('Y-m-d\TH:i:s\Z'),
        'resource_type' => 'capture',
        'event_type' => $type,
        'summary' => $type,
        'resource' => $resource,
    ];
}

/**
 * A throwaway certificate authority, written to a temp file the gateway can be pointed at.
 *
 * @return array{key:\OpenSSLAsymmetricKey,cert:string,file:string}
 */
function paypalTestCa(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $config = tempnam(sys_get_temp_dir(), 'scca');
    file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[v3_ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n");
    $csr = openssl_csr_new(['commonName' => 'Spare Change Test Root CA'], $key, ['digest_alg' => 'sha256', 'config' => $config]);
    $x509 = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'v3_ca'], random_int(1, PHP_INT_MAX));
    openssl_x509_export($x509, $pem);
    $file = tempnam(sys_get_temp_dir(), 'scca') . '.pem';
    file_put_contents($file, $pem);
    @unlink($config);

    return ['key' => $key, 'cert' => $pem, 'file' => $file];
}

/**
 * A key pair and a certificate with PayPal's subject name — signed by `$ca`, or self-signed.
 *
 * @return array{key:\OpenSSLAsymmetricKey,cert:string}
 */
function paypalTestCert(string $cn = PayPalSignature::CERT_CN, int $days = 30, ?array $ca = null): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => $cn, 'organizationName' => 'PayPal, Inc.', 'countryName' => 'US'], $key, ['digest_alg' => 'sha256']);
    $x509 = openssl_csr_sign($csr, $ca['cert'] ?? null, $ca['key'] ?? $key, $days, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
    openssl_x509_export($x509, $pem);

    return ['key' => $key, 'cert' => $pem];
}

/**
 * Signed PayPal delivery: [body, headers].
 *
 * @return array{0:string,1:array<string,string>}
 */
function signedPayPal(array $event, string $webhookId, \OpenSSLAsymmetricKey $key, string $certUrl): array
{
    $body = json_encode($event, JSON_UNESCAPED_SLASHES);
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
