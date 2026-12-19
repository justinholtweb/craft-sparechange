<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Events;

use JustinHoltWeb\SpareChange\Gateways\GatewayInterface;

/**
 * Add gateway classes to `$gateways` to register them. (5.x: `Gateways::EVENT_REGISTER_GATEWAY_TYPES`)
 */
final class GatewayTypesResolving
{
    /** @param array<int, class-string<GatewayInterface>> $gateways */
    public function __construct(
        public array $gateways = [],
    ) {}
}
