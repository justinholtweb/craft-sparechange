<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use craft\base\Component;
use justinholtweb\sparechange\events\RegisterGatewaysEvent;
use justinholtweb\sparechange\gateways\GatewayInterface;
use justinholtweb\sparechange\gateways\http\GuzzleTransport;
use justinholtweb\sparechange\gateways\http\TransportInterface;
use justinholtweb\sparechange\gateways\Offline;
use justinholtweb\sparechange\gateways\PayPal;
use justinholtweb\sparechange\gateways\Stripe;
use justinholtweb\sparechange\models\DonationForm;
use justinholtweb\sparechange\Plugin;

/**
 * The gateway registry and the HTTP transport they share.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Gateways extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_REGISTER_GATEWAY_TYPES = 'registerGatewayTypes';

    // Properties
    // =========================================================================

    /** @var array<string,GatewayInterface>|null */
    private ?array $_gateways = null;

    private ?TransportInterface $_transport = null;

    // Public Methods
    // =========================================================================

    /**
     * @return array<string,GatewayInterface> handle => gateway
     */
    public function getAllGateways(): array
    {
        if ($this->_gateways !== null) {
            return $this->_gateways;
        }

        $event = new RegisterGatewaysEvent(['gateways' => [new Stripe(), new PayPal(), new Offline()]]);
        $this->trigger(self::EVENT_REGISTER_GATEWAY_TYPES, $event);

        $this->_gateways = [];

        foreach ($event->gateways as $gateway) {
            if ($gateway instanceof GatewayInterface) {
                $this->_gateways[$gateway->getHandle()] = $gateway;
            }
        }

        return $this->_gateways;
    }

    public function getGatewayByHandle(string $handle): ?GatewayInterface
    {
        return $this->getAllGateways()[$handle] ?? null;
    }

    /**
     * Gateways a donor may use on a form right now: enabled, configured for the current mode,
     * allowed by the form, and able to do recurring if the gift recurs.
     *
     * @return GatewayInterface[]
     */
    public function getAvailableGateways(?DonationForm $form = null, bool $recurring = false): array
    {
        $testMode = Plugin::getInstance()->getSettings()->isTestMode();
        $out = [];

        foreach ($this->getAllGateways() as $handle => $gateway) {
            if (!$gateway->isEnabled() || !$gateway->isConfigured($testMode)) {
                continue;
            }

            if ($form !== null && $form->gateways !== [] && !in_array($handle, $form->gateways, true)) {
                continue;
            }

            if ($recurring && !$gateway->supportsRecurring()) {
                continue;
            }

            $out[] = $gateway;
        }

        return $out;
    }

    public function getTransport(): TransportInterface
    {
        return $this->_transport ??= new GuzzleTransport();
    }

    /** Swaps the transport (the test suite's fake). */
    public function setTransport(?TransportInterface $transport): void
    {
        $this->_transport = $transport;
    }

    /** Forgets the registry so a newly registered gateway is seen. */
    public function reset(): void
    {
        $this->_gateways = null;
    }
}
