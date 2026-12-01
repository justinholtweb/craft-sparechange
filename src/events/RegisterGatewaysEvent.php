<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\events;

use justinholtweb\sparechange\gateways\GatewayInterface;
use yii\base\Event;

/**
 * Lets a module add a gateway: `$event->gateways[] = new MyGateway();`
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class RegisterGatewaysEvent extends Event
{
    /** @var array<int,GatewayInterface|mixed> Anything that is not a GatewayInterface is ignored. */
    public array $gateways = [];
}
