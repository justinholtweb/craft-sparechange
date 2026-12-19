<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways;

use Illuminate\Support\Facades\Log;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Enums\EventType;
use JustinHoltWeb\SpareChange\Gateways\Http\GatewayHttpException;
use JustinHoltWeb\SpareChange\Gateways\Http\HttpResponse;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Models\PaymentContext;
use JustinHoltWeb\SpareChange\Models\PaymentStart;
use JustinHoltWeb\SpareChange\Models\Settings;
use JustinHoltWeb\SpareChange\Models\Subscription;

use function CraftCms\Cms\t;

/**
 * PayPal: Orders v2 for one-time gifts, the Subscriptions API for recurring ones.
 *
 * **One-time.** An order is created with our reference as `custom_id`; the donor approves it at
 * PayPal and comes back; the server *captures* it with its own credentials, and the capture
 * response — an authenticated API answer — is what marks the gift paid. The
 * `PAYMENT.CAPTURE.COMPLETED` webhook reports the same capture id, so whichever arrives second
 * finds nothing to do.
 *
 * **Recurring.** Plans are created on demand per amount/currency/interval and cached. The first
 * and every later payment arrive as `PAYMENT.SALE.COMPLETED` under the subscription id.
 *
 * **Return URL.** PayPal appends `?token=<order id>`. Craft 5.9+ rejected an unknown token with a
 * 400, so Spare Change 5 renamed it to `paypalToken`; Craft 6 lets an unknown token through, so
 * it arrives as `token`. Either way it is only a hint: the order captured is always the one stored
 * on the donation.
 *
 * Amounts travel as decimal strings ("10.00") and are parsed with {@see Money::toMinor()}.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class PayPal extends BaseGateway
{
    // Constants
    // =========================================================================

    public const LIVE_API = 'https://api-m.paypal.com/';
    public const SANDBOX_API = 'https://api-m.sandbox.paypal.com/';

    /**
     * CA bundle for certificate-mode verification. Null = the system bundle. Code-only (the test
     * suite points it at its own CA); never read from a request or a setting.
     */
    public ?string $caFile = null;

    /** @var array<string,string> mode => access token, for the life of the request */
    private array $_tokens = [];

    // Public Methods
    // =========================================================================

    public function getHandle(): string
    {
        return 'paypal';
    }

    public function getName(): string
    {
        return 'PayPal';
    }

    public function getDonorLabel(): string
    {
        return 'PayPal';
    }

    public function isEnabled(): bool
    {
        return $this->settings()->paypalEnabled;
    }

    public function isConfigured(bool $testMode): bool
    {
        [$id, $secret] = $this->credentials($testMode);

        return $id !== '' && $secret !== '';
    }

    public function supportsRecurring(): bool
    {
        return true;
    }

    public function supportsRefunds(): bool
    {
        return true;
    }

    public function getFeeRate(): array
    {
        return [$this->settings()->paypalFeePercent, $this->settings()->paypalFeeFixed];
    }

    // Starting payments
    // -------------------------------------------------------------------------

    public function startPayment(Donation $donation, PaymentContext $context): PaymentStart
    {
        $order = $this->request('POST', 'v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $donation->reference,
                'custom_id' => $donation->reference,
                'invoice_id' => $donation->reference,
                'description' => mb_substr($context->description, 0, 127),
                'amount' => [
                    'currency_code' => $donation->currency,
                    'value' => Money::toDecimal($donation->totalAmount, $donation->currency),
                ],
            ]],
            'application_context' => array_filter([
                'brand_name' => $this->settings()->paypalBrandName ?: null,
                'shipping_preference' => 'NO_SHIPPING',
                'user_action' => 'PAY_NOW',
                'return_url' => $context->returnUrl,
                'cancel_url' => $context->cancelUrl,
            ]),
        ], $context->testMode, $donation->reference . '-order');

        return new PaymentStart(redirectUrl: $this->link($order, ['approve', 'payer-action']), paymentRef: $order['id'] ?? null);
    }

    public function startSubscription(Donation $donation, Subscription $subscription, PaymentContext $context): PaymentStart
    {
        $planId = $this->planId($subscription, $context->testMode);

        $result = $this->request('POST', 'v1/billing/subscriptions', [
            'plan_id' => $planId,
            'custom_id' => $donation->reference . ':' . $subscription->reference,
            'subscriber' => array_filter([
                'email_address' => $donation->email,
                'name' => array_filter(['given_name' => $donation->firstName, 'surname' => $donation->lastName]) ?: null,
            ]),
            'application_context' => array_filter([
                'brand_name' => $this->settings()->paypalBrandName ?: null,
                'shipping_preference' => 'NO_SHIPPING',
                'user_action' => 'SUBSCRIBE_NOW',
                'return_url' => $context->returnUrl,
                'cancel_url' => $context->cancelUrl,
            ]),
        ], $context->testMode, $subscription->reference . '-subscription');

        return new PaymentStart(
            redirectUrl: $this->link($result, ['approve']),
            paymentRef: $result['id'] ?? null,
            subscriptionRef: $result['id'] ?? null,
        );
    }

    public function completeReturn(Donation $donation, array $query): array
    {
        $orderId = $query['token'] ?? $query['paypalToken'] ?? null;
        $subscriptionId = $query['subscription_id'] ?? null;

        if (is_string($subscriptionId) && $subscriptionId !== '' && $donation->subscriptionId !== null) {
            $subscription = $this->request('GET', 'v1/billing/subscriptions/' . rawurlencode($subscriptionId), null, $donation->testMode);
            [$donationRef] = array_pad(explode(':', (string)($subscription['custom_id'] ?? '')), 2, null);

            if ($donationRef === null || $donation->reference === null || !hash_equals($donation->reference, $donationRef)) {
                return [];
            }

            return $this->fromSubscriptionResource($subscription, $donation->testMode, GatewayEvent::SOURCE_API);
        }

        // Only the order this donation was started with may be captured for it.
        if (!is_string($orderId) || $orderId === '' || $orderId !== $donation->paymentRef) {
            return [];
        }

        try {
            $order = $this->request('POST', 'v2/checkout/orders/' . rawurlencode($orderId) . '/capture', [], $donation->testMode, $donation->reference . '-capture');
        } catch (GatewayHttpException $e) {
            // Already captured (a refresh of the return page): read the order instead.
            if (str_contains($e->getMessage(), 'ORDER_ALREADY_CAPTURED')) {
                $order = $this->request('GET', 'v2/checkout/orders/' . rawurlencode($orderId), null, $donation->testMode);
            } else {
                throw $e;
            }
        }

        return $this->fromOrder($order, $donation, GatewayEvent::SOURCE_API);
    }

    public function fetchPayment(Donation $donation): array
    {
        if ($donation->paymentRef === null || $donation->subscriptionId !== null) {
            return [];
        }

        $order = $this->request('GET', 'v2/checkout/orders/' . rawurlencode($donation->paymentRef), null, $donation->testMode);

        return $this->fromOrder($order, $donation, GatewayEvent::SOURCE_API);
    }

    // Refunds & cancellations
    // -------------------------------------------------------------------------

    public function refund(Donation $donation, ?int $amount = null): array
    {
        if ($donation->transactionRef === null) {
            throw new \RuntimeException('This donation has no PayPal capture to refund.');
        }

        $body = $amount === null ? [] : ['amount' => ['currency_code' => $donation->currency, 'value' => Money::toDecimal($amount, $donation->currency)]];
        $path = $donation->isRenewal || $donation->subscriptionId !== null
            ? 'v1/payments/sale/' . rawurlencode($donation->transactionRef) . '/refund'
            : 'v2/payments/captures/' . rawurlencode($donation->transactionRef) . '/refund';

        if (str_starts_with($path, 'v1/') && $amount !== null) {
            $body = ['amount' => ['total' => Money::toDecimal($amount, $donation->currency), 'currency' => $donation->currency]];
        }

        $refund = $this->request('POST', $path, $body, $donation->testMode, $donation->reference . '-refund-' . ($amount ?? 'all') . '-' . $donation->refundedAmount);

        return [$this->refundEvent($refund, $donation->testMode, GatewayEvent::SOURCE_API, $donation->transactionRef, $donation)];
    }

    public function cancelSubscription(Subscription $subscription): array
    {
        if ($subscription->gatewaySubscriptionRef === null) {
            throw new \RuntimeException('This recurring gift has no PayPal subscription.');
        }

        $this->request('POST', 'v1/billing/subscriptions/' . rawurlencode($subscription->gatewaySubscriptionRef) . '/cancel', [
            'reason' => 'Cancelled by the donor or the organization.',
        ], $subscription->testMode);

        // 204 on success; the authenticated call succeeding is the proof.
        return [$this->event(EventType::SubscriptionStatus, $subscription->testMode, [
            'source' => GatewayEvent::SOURCE_API,
            'subscriptionRef' => $subscription->gatewaySubscriptionRef,
            'subscriptionStatus' => 'cancelled',
        ])];
    }

    // Webhooks
    // -------------------------------------------------------------------------

    public function verifyWebhook(string $body, array $headers): array
    {
        $ids = array_filter([
            'live' => Settings::env($this->settings()->paypalWebhookId),
            'test' => Settings::env($this->settings()->paypalSandboxWebhookId),
        ]);

        if ($ids === []) {
            throw new WebhookVerificationException('PayPal webhooks are not configured: set a webhook ID.', 403);
        }

        $transmissionId = $headers['paypal-transmission-id'] ?? '';
        $time = $headers['paypal-transmission-time'] ?? '';
        $signature = $headers['paypal-transmission-sig'] ?? '';
        $certUrl = $headers['paypal-cert-url'] ?? '';
        $algo = $headers['paypal-auth-algo'] ?? 'SHA256withRSA';

        if ($transmissionId === '' || $time === '' || $signature === '' || $certUrl === '') {
            throw new WebhookVerificationException('Missing PayPal transmission headers.');
        }

        if (strcasecmp($algo, 'SHA256withRSA') !== 0) {
            throw new WebhookVerificationException('Unsupported PayPal signature algorithm.');
        }

        // In both modes: a delivery naming a certificate anywhere but PayPal is not PayPal's.
        if (!PayPalSignature::isAllowedCertUrl($certUrl)) {
            throw new WebhookVerificationException('PayPal certificate URL is not on a PayPal host.');
        }

        $payload = json_decode($body, true);

        if (!is_array($payload) || !isset($payload['id'], $payload['event_type'])) {
            throw new WebhookVerificationException('Not a PayPal event.');
        }

        if ($this->settings()->paypalWebhookVerification !== Settings::PAYPAL_VERIFY_CERTIFICATE) {
            return $this->verifyWithApi($ids, $headers, $payload);
        }

        $cert = $this->certificate($certUrl);
        $last = null;

        foreach ($ids as $mode => $webhookId) {
            try {
                PayPalSignature::verify(PayPalSignature::message($transmissionId, $time, $webhookId, $body), $signature, $cert, null, $this->caFile);
            } catch (WebhookVerificationException $e) {
                $last = $e;
                continue;
            }

            return ['payload' => $payload, 'testMode' => $mode === 'test'];
        }

        throw $last ?? new WebhookVerificationException('Signature does not match.');
    }

    /**
     * Asks PayPal whether it sent this delivery (`POST /v1/notifications/verify-webhook-signature`)
     * with each configured mode's own credentials and webhook id. Only `SUCCESS` passes; an
     * unreachable PayPal is a 503 so the delivery is retried rather than accepted.
     *
     * @param array<string,string> $ids mode => webhook id
     * @param array<string,string> $headers
     * @return array{payload:array<string,mixed>,testMode:bool}
     * @throws WebhookVerificationException
     */
    private function verifyWithApi(array $ids, array $headers, array $payload): array
    {
        $reachable = false;

        foreach ($ids as $mode => $webhookId) {
            $testMode = $mode === 'test';

            if (!$this->isConfigured($testMode)) {
                continue;
            }

            try {
                $result = $this->request('POST', 'v1/notifications/verify-webhook-signature', [
                    'auth_algo' => $headers['paypal-auth-algo'] ?? 'SHA256withRSA',
                    'cert_url' => $headers['paypal-cert-url'] ?? '',
                    'transmission_id' => $headers['paypal-transmission-id'] ?? '',
                    'transmission_sig' => $headers['paypal-transmission-sig'] ?? '',
                    'transmission_time' => $headers['paypal-transmission-time'] ?? '',
                    'webhook_id' => $webhookId,
                    'webhook_event' => $payload,
                ], $testMode);
            } catch (GatewayHttpException $e) {
                Log::warning('PayPal signature check failed to run: ' . $e->getMessage());
                continue;
            }

            $reachable = true;

            if (($result['verification_status'] ?? '') === 'SUCCESS') {
                return ['payload' => $payload, 'testMode' => $testMode];
            }
        }

        if (!$reachable) {
            throw new WebhookVerificationException('PayPal could not be asked to verify this webhook.', 503);
        }

        throw new WebhookVerificationException('PayPal says the signature does not match.');
    }

    public function getWebhookEventId(array $payload): ?string
    {
        return isset($payload['id']) && is_string($payload['id']) ? $payload['id'] : null;
    }

    public function getWebhookEventType(array $payload): string
    {
        return (string)($payload['event_type'] ?? '');
    }

    public function normalizeWebhook(array $payload, bool $testMode): array
    {
        $resource = $payload['resource'] ?? null;

        if (!is_array($resource)) {
            return [];
        }

        $events = match ((string)($payload['event_type'] ?? '')) {
            'PAYMENT.CAPTURE.COMPLETED' => [$this->captureEvent(EventType::PaymentSucceeded, $resource, $testMode)],
            'PAYMENT.CAPTURE.PENDING' => [$this->captureEvent(EventType::PaymentProcessing, $resource, $testMode)],
            'PAYMENT.CAPTURE.DENIED',
            'PAYMENT.CAPTURE.DECLINED' => [$this->captureEvent(EventType::PaymentFailed, $resource, $testMode)],
            'PAYMENT.CAPTURE.REFUNDED',
            'PAYMENT.CAPTURE.REVERSED' => [$this->refundEvent($resource, $testMode, GatewayEvent::SOURCE_WEBHOOK, $this->upLink($resource, '/captures/'))],
            'PAYMENT.SALE.COMPLETED' => $this->saleEvents($resource, $testMode),
            'PAYMENT.SALE.REFUNDED',
            'PAYMENT.SALE.REVERSED' => [$this->refundEvent($resource, $testMode, GatewayEvent::SOURCE_WEBHOOK, isset($resource['sale_id']) ? (string)$resource['sale_id'] : null)],
            'BILLING.SUBSCRIPTION.ACTIVATED',
            'BILLING.SUBSCRIPTION.UPDATED',
            'BILLING.SUBSCRIPTION.RE-ACTIVATED',
            'BILLING.SUBSCRIPTION.CANCELLED',
            'BILLING.SUBSCRIPTION.SUSPENDED',
            'BILLING.SUBSCRIPTION.EXPIRED' => $this->fromSubscriptionResource($resource, $testMode, GatewayEvent::SOURCE_WEBHOOK),
            'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => [$this->event(EventType::SubscriptionPaymentFailed, $testMode, [
                'subscriptionRef' => $resource['id'] ?? null,
                'message' => 'A recurring PayPal payment failed.',
            ])],
            'CUSTOMER.DISPUTE.CREATED' => $this->disputeEvents($resource, $testMode, EventType::DisputeOpened),
            'CUSTOMER.DISPUTE.RESOLVED' => $this->disputeEvents($resource, $testMode, EventType::DisputeClosed),
            default => [],
        };

        $occurredAt = self::date($payload['create_time'] ?? null);

        foreach ($events as $event) {
            $event->occurredAt ??= $occurredAt;
        }

        return $events;
    }

    // Normalisers
    // -------------------------------------------------------------------------

    /**
     * An order (from capture or a read) → the facts about this donation's capture.
     *
     * @return GatewayEvent[]
     */
    public function fromOrder(array $order, Donation $donation, string $source): array
    {
        $unit = $order['purchase_units'][0] ?? [];
        $reference = $unit['custom_id'] ?? ($unit['reference_id'] ?? null);

        if (!is_string($reference) || $donation->reference === null || !hash_equals($donation->reference, $reference)) {
            return [];
        }

        $capture = $unit['payments']['captures'][0] ?? null;

        if (!is_array($capture)) {
            return [];
        }

        $type = match ((string)($capture['status'] ?? '')) {
            'COMPLETED' => EventType::PaymentSucceeded,
            'PENDING' => EventType::PaymentProcessing,
            'DECLINED', 'FAILED' => EventType::PaymentFailed,
            default => null,
        };

        if ($type === null) {
            return [];
        }

        $capture['custom_id'] ??= $reference;
        $capture['supplementary_data']['related_ids']['order_id'] ??= $order['id'] ?? null;
        $event = $this->captureEvent($type, $capture, $donation->testMode);
        $event->source = $source;
        $event->email = $order['payer']['email_address'] ?? null;

        return [$event];
    }

    // Private Methods
    // =========================================================================

    private function captureEvent(EventType $type, array $capture, bool $testMode): GatewayEvent
    {
        $currency = (string)($capture['amount']['currency_code'] ?? '');

        return $this->event($type, $testMode, [
            'donationReference' => $capture['custom_id'] ?? ($capture['invoice_id'] ?? null),
            'paymentRef' => $capture['supplementary_data']['related_ids']['order_id'] ?? null,
            'transactionRef' => $capture['id'] ?? null,
            'amount' => $this->minor($capture['amount']['value'] ?? null, $currency),
            'currency' => $currency !== '' ? strtoupper($currency) : null,
            'message' => isset($capture['status_details']['reason']) ? (string)$capture['status_details']['reason'] : null,
        ]);
    }

    /**
     * A v2 capture refund or a v1 sale refund → the cumulative refunded amount where PayPal gives
     * it (`seller_payable_breakdown.total_refunded_amount`, `total_refunded_amount`).
     */
    private function refundEvent(array $refund, bool $testMode, string $source, ?string $transactionRef, ?Donation $donation = null): GatewayEvent
    {
        $total = $refund['seller_payable_breakdown']['total_refunded_amount'] ?? ($refund['total_refunded_amount'] ?? null);
        $value = is_array($total) ? ($total['value'] ?? null) : null;
        $currency = is_array($total) ? (string)($total['currency_code'] ?? $total['currency'] ?? '') : '';

        if ($value === null) {
            // No cumulative figure: this refund's own amount on top of what the donation already
            // records. Only reachable from an API response we initiated, so it can't be doubled
            // by a redelivery (those carry the cumulative breakdown and are deduplicated anyway).
            $own = $refund['amount'] ?? [];
            $currency = (string)($own['currency_code'] ?? $own['currency'] ?? ($donation->currency ?? ''));
            $amount = ($donation->refundedAmount ?? 0) + ($this->minor($own['value'] ?? $own['total'] ?? null, $currency) ?? 0);
        } else {
            $amount = $this->minor($value, $currency);
        }

        return $this->event(EventType::Refunded, $testMode, [
            'source' => $source,
            'donationReference' => $refund['custom_id'] ?? null,
            'transactionRef' => $transactionRef,
            'amount' => $amount,
            'currency' => $currency !== '' ? strtoupper($currency) : null,
        ]);
    }

    /** @return GatewayEvent[] */
    private function saleEvents(array $sale, bool $testMode): array
    {
        $subscriptionId = $sale['billing_agreement_id'] ?? null;

        if (!is_string($subscriptionId) || $subscriptionId === '') {
            return [];
        }

        $currency = (string)($sale['amount']['currency'] ?? '');
        [$donationRef, $subscriptionRef] = array_pad(explode(':', (string)($sale['custom'] ?? '')), 2, null);

        return [$this->event(EventType::SubscriptionPayment, $testMode, [
            'donationReference' => $donationRef ?: null,
            'subscriptionReference' => $subscriptionRef ?: null,
            'subscriptionRef' => $subscriptionId,
            'transactionRef' => $sale['id'] ?? null,
            'amount' => $this->minor($sale['amount']['total'] ?? null, $currency),
            'currency' => $currency !== '' ? strtoupper($currency) : null,
        ])];
    }

    /** @return GatewayEvent[] */
    private function fromSubscriptionResource(array $resource, bool $testMode, string $source): array
    {
        if (!isset($resource['id'])) {
            return [];
        }

        $status = match ((string)($resource['status'] ?? '')) {
            'APPROVAL_PENDING', 'APPROVED' => 'pending',
            'ACTIVE' => 'active',
            'SUSPENDED' => 'paused',
            'CANCELLED' => 'cancelled',
            'EXPIRED' => 'expired',
            default => null,
        };

        [$donationRef, $subscriptionRef] = array_pad(explode(':', (string)($resource['custom_id'] ?? '')), 2, null);
        $props = [
            'source' => $source,
            'subscriptionRef' => (string)$resource['id'],
            'donationReference' => $donationRef ?: null,
            'subscriptionReference' => $subscriptionRef ?: null,
            'customerRef' => $resource['subscriber']['payer_id'] ?? null,
            'email' => $resource['subscriber']['email_address'] ?? null,
            'nextPaymentAt' => self::date($resource['billing_info']['next_billing_time'] ?? null),
        ];

        $events = [$this->event(EventType::SubscriptionLinked, $testMode, $props)];

        if ($status !== null) {
            $events[] = $this->event(EventType::SubscriptionStatus, $testMode, $props + ['subscriptionStatus' => $status]);
        }

        return $events;
    }

    /** @return GatewayEvent[] */
    private function disputeEvents(array $dispute, bool $testMode, EventType $type): array
    {
        $events = [];

        foreach ((array)($dispute['disputed_transactions'] ?? []) as $transaction) {
            $id = $transaction['seller_transaction_id'] ?? null;

            if (is_string($id)) {
                $events[] = $this->event($type, $testMode, [
                    'transactionRef' => $id,
                    'message' => $type === EventType::DisputeClosed
                        ? (($dispute['dispute_outcome']['outcome_code'] ?? '') === 'RESOLVED_SELLER_FAVOUR' ? 'won' : 'lost')
                        : (string)($dispute['reason'] ?? ''),
                ]);
            }
        }

        return $events;
    }

    private function minor(mixed $value, string $currency): ?int
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }

        try {
            return Money::toMinor((string)$value, $currency !== '' ? $currency : 'USD');
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** The id at the end of a resource's `up` link that contains `$segment`. */
    private function upLink(array $resource, string $segment): ?string
    {
        foreach ((array)($resource['links'] ?? []) as $link) {
            $href = (string)($link['href'] ?? '');

            if (($link['rel'] ?? '') === 'up' && str_contains($href, $segment)) {
                return basename((string)parse_url($href, PHP_URL_PATH));
            }
        }

        return null;
    }

    /** @param string[] $rels */
    private function link(array $resource, array $rels): ?string
    {
        foreach ((array)($resource['links'] ?? []) as $link) {
            if (in_array($link['rel'] ?? '', $rels, true) && is_string($link['href'] ?? null)) {
                return $link['href'];
            }
        }

        return null;
    }

    /** The billing plan for this amount, currency and interval, created once. */
    private function planId(Subscription $subscription, bool $testMode): string
    {
        [$interval, $count] = $subscription->getFrequency()->interval();
        $mode = $testMode ? 'test' : 'live';
        $key = "plan:$mode:{$subscription->currency}:{$subscription->totalAmount}:$interval:$count";

        if (($cached = $this->cacheGet($key)) !== null) {
            return $cached;
        }

        $productKey = "product:$mode";
        $productId = $this->cacheGet($productKey);

        if ($productId === null) {
            $product = $this->request('POST', 'v1/catalogs/products', [
                'name' => t('Recurring donation', category: 'spare-change'),
                'type' => 'SERVICE',
                'category' => 'CHARITY',
            ], $testMode, 'sparechange-product-' . $mode);
            $productId = (string)($product['id'] ?? '');

            if ($productId === '') {
                throw new GatewayHttpException('PayPal did not return a product.');
            }

            $this->cacheSet($productKey, $productId);
        }

        $plan = $this->request('POST', 'v1/billing/plans', [
            'product_id' => $productId,
            'name' => mb_substr($subscription->getSummary(), 0, 127),
            'billing_cycles' => [[
                'frequency' => ['interval_unit' => strtoupper($interval), 'interval_count' => $count],
                'tenure_type' => 'REGULAR',
                'sequence' => 1,
                'total_cycles' => 0,
                'pricing_scheme' => ['fixed_price' => [
                    'value' => Money::toDecimal($subscription->totalAmount, $subscription->currency),
                    'currency_code' => $subscription->currency,
                ]],
            ]],
            'payment_preferences' => ['auto_bill_outstanding' => true, 'payment_failure_threshold' => 3],
        ], $testMode, 'sparechange-' . md5($key));

        $planId = (string)($plan['id'] ?? '');

        if ($planId === '') {
            throw new GatewayHttpException('PayPal did not return a plan.');
        }

        $this->cacheSet($key, $planId);

        return $planId;
    }

    /** The PEM at a PayPal certificate URL, fetched once and cached. */
    private function certificate(string $url): string
    {
        $key = 'cert:' . hash('sha256', $url);

        if (($cached = $this->cacheGet($key)) !== null) {
            return $cached;
        }

        // The transport follows no redirects, so a 3xx can't move this fetch off PayPal's host.
        $response = $this->transport()->request('GET', $url);

        if ($response->status !== 200 || !str_contains($response->body, 'BEGIN CERTIFICATE')) {
            throw new WebhookVerificationException('Could not fetch the PayPal certificate.');
        }

        $this->cacheSet($key, $response->body);

        return $response->body;
    }

    /** @return array{0:string,1:string} */
    private function credentials(bool $testMode): array
    {
        $settings = $this->settings();

        return $testMode
            ? [Settings::env($settings->paypalSandboxClientId), Settings::env($settings->paypalSandboxSecret)]
            : [Settings::env($settings->paypalClientId), Settings::env($settings->paypalSecret)];
    }

    private function base(bool $testMode): string
    {
        return $testMode ? self::SANDBOX_API : self::LIVE_API;
    }

    private function accessToken(bool $testMode): string
    {
        $mode = $testMode ? 'test' : 'live';

        if (isset($this->_tokens[$mode])) {
            return $this->_tokens[$mode];
        }

        [$id, $secret] = $this->credentials($testMode);

        if ($id === '' || $secret === '') {
            throw new GatewayHttpException('PayPal is not configured for ' . ($testMode ? 'sandbox' : 'live') . ' mode.');
        }

        $response = $this->transport()->request('POST', $this->base($testMode) . 'v1/oauth2/token', [
            'auth' => [$id, $secret],
            'form' => ['grant_type' => 'client_credentials'],
        ]);
        $data = $response->json();

        if (!$response->isOk() || !isset($data['access_token'])) {
            throw new GatewayHttpException('PayPal refused the credentials.', $response);
        }

        return $this->_tokens[$mode] = (string)$data['access_token'];
    }

    /** @return array<string,mixed> */
    private function request(string $method, string $path, ?array $json, bool $testMode, ?string $requestId = null): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->accessToken($testMode),
            'Content-Type' => 'application/json',
            'Prefer' => 'return=representation',
        ];

        if ($requestId !== null) {
            $headers['PayPal-Request-Id'] = 'sparechange-' . $requestId;
        }

        $options = ['headers' => $headers];

        if ($json !== null) {
            $options['body'] = $json === [] ? '{}' : (string)json_encode($json, JSON_UNESCAPED_SLASHES);
        }

        $response = $this->transport()->request($method, $this->base($testMode) . $path, $options);

        return $this->decode($response);
    }

    /** @return array<string,mixed> */
    private function decode(HttpResponse $response): array
    {
        if ($response->isOk()) {
            return $response->json();
        }

        $data = $response->json();
        $detail = $data['details'][0]['issue'] ?? ($data['name'] ?? 'HTTP ' . $response->status);

        throw new GatewayHttpException('PayPal: ' . $detail . (isset($data['message']) ? ' — ' . $data['message'] : ''), $response);
    }
}
