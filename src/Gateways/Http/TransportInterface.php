<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways\Http;

/**
 * Every byte a gateway sends over the network goes through this.
 *
 * Production uses {@see GuzzleTransport}; the integration suite swaps in a recording fake, which
 * is how the whole gateway layer is exercised with no outbound network.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
interface TransportInterface
{
    /**
     * @param  array{headers?:array<string,string>,form?:array<string,mixed>,json?:array<string,mixed>,body?:string,auth?:array{0:string,1:string}}  $options
     *
     * @throws GatewayHttpException when the request could not be made at all
     */
    public function request(string $method, string $url, array $options = []): HttpResponse;
}
