<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Events;

use JustinHoltWeb\SpareChange\Gateways\GatewayInterface;

/**
 * Add gateway instances to `$gateways` to register them, keyed by nothing in particular; a
 * gateway is known by its handle. (5.x: `Gateways::EVENT_REGISTER_GATEWAY_TYPES`)
 */
final class GatewayTypesResolving
{
    /** @param list<GatewayInterface> $gateways */
    public function __construct(
        public array $gateways = [],
    ) {}
}
