<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\gateways\http;

use Craft;
use GuzzleHttp\Exception\GuzzleException;

/**
 * The production transport: Craft's Guzzle client, TLS verification on, short timeouts, and
 * HTTP errors returned as responses rather than thrown so the gateway can read the error body.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class GuzzleTransport implements TransportInterface
{
    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        $guzzle = ['http_errors' => false, 'allow_redirects' => false, 'verify' => true, 'timeout' => 30, 'connect_timeout' => 10, 'headers' => $options['headers'] ?? []];

        if (isset($options['form'])) {
            // Stripe wants nested params bracketed (`metadata[key]=v`), which http_build_query does.
            $guzzle['body'] = http_build_query($options['form'], '', '&');
            $guzzle['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
        } elseif (isset($options['json'])) {
            $guzzle['json'] = $options['json'];
        } elseif (isset($options['body'])) {
            $guzzle['body'] = $options['body'];
        }

        if (isset($options['auth'])) {
            $guzzle['auth'] = $options['auth'];
        }

        try {
            $response = Craft::createGuzzleClient()->request($method, $url, $guzzle);
        } catch (GuzzleException $e) {
            throw new GatewayHttpException('Could not reach ' . (parse_url($url, PHP_URL_HOST) ?: 'the gateway') . ': ' . $e->getMessage(), null, $e);
        }

        $headers = [];

        foreach ($response->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', $values);
        }

        return new HttpResponse($response->getStatusCode(), (string)$response->getBody(), $headers);
    }
}
