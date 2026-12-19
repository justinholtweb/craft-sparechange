<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways;

use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Models\PaymentContext;
use JustinHoltWeb\SpareChange\Models\PaymentStart;
use JustinHoltWeb\SpareChange\Models\Subscription;
use JustinHoltWeb\SpareChange\Services\Gateways;

/**
 * A way to take money.
 *
 * The contract that keeps the ledger honest: **a gateway never changes a donation.** It starts
 * payments, proves webhooks, and translates what it proved into {@see GatewayEvent}s; the
 * ledger decides what they mean. Every method that reports a payment state returns events built
 * only from a verified webhook or from the response to an authenticated API call this server made.
 *
 * Register more with {@see Gateways::EVENT_REGISTER_GATEWAY_TYPES}.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
interface GatewayInterface
{
    /** Stable identifier stored on every donation (`stripe`, `paypal`, `offline`). */
    public function getHandle(): string;

    /** Name for staff screens. */
    public function getName(): string;

    /** Label for the donor ("Card", "PayPal", "Check or bank transfer"). */
    public function getDonorLabel(): string;

    /** Switched on in the settings. */
    public function isEnabled(): bool;

    /** Has the credentials it needs for the current mode. */
    public function isConfigured(bool $testMode): bool;

    public function supportsRecurring(): bool;

    public function supportsRefunds(): bool;

    /** Whether the gateway pays by itself (Stripe, PayPal) or needs staff to record money (offline). */
    public function isOffline(): bool;

    /**
     * Fee-recovery rate: [basis points, fixed minor units].
     *
     * @return array{0:int,1:int}
     */
    public function getFeeRate(): array;

    /** Starts a one-time payment for a pending donation. */
    public function startPayment(Donation $donation, PaymentContext $context): PaymentStart;

    /** Starts a recurring gift; `$donation` is its first (initial) donation. */
    public function startSubscription(Donation $donation, Subscription $subscription, PaymentContext $context): PaymentStart;

    /**
     * The donor came back. Ask the gateway — with our own credentials — what happened.
     *
     * Never trusts the query string for anything but *which* object to look up, and checks that
     * the object belongs to this donation before returning a fact about it.
     *
     * @param  array<string,mixed>  $query
     * @return GatewayEvent[]
     */
    public function completeReturn(Donation $donation, array $query): array;

    /**
     * Proves a webhook came from the gateway, on the raw body, before anything is decoded.
     *
     * @param  array<string,string>  $headers  Lower-cased names.
     * @return array{payload:array<string,mixed>,testMode:bool}
     *
     * @throws WebhookVerificationException
     */
    public function verifyWebhook(string $body, array $headers): array;

    /** The gateway's unique id for a delivery's event (the idempotency key). */
    public function getWebhookEventId(array $payload): ?string;

    public function getWebhookEventType(array $payload): string;

    /**
     * @return GatewayEvent[] Empty when the event isn't one Spare Change acts on.
     */
    public function normalizeWebhook(array $payload, bool $testMode): array;

    /**
     * Refunds `$amount` (null = everything left) and returns what the gateway reported.
     *
     * @return GatewayEvent[]
     */
    public function refund(Donation $donation, ?int $amount = null): array;

    /** @return GatewayEvent[] */
    public function cancelSubscription(Subscription $subscription): array;

    /**
     * Reads the payment's current state from the gateway (for reconcile).
     *
     * @return GatewayEvent[]
     */
    public function fetchPayment(Donation $donation): array;

    /**
     * What the front-end script needs (publishable key, mode). Never a secret.
     *
     * @return array<string,mixed>
     */
    public function getClientConfig(bool $testMode): array;
}
