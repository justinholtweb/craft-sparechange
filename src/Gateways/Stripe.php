<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways;

use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Enums\EventType;
use JustinHoltWeb\SpareChange\Gateways\Http\GatewayHttpException;
use JustinHoltWeb\SpareChange\Gateways\Http\HttpResponse;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Models\PaymentContext;
use JustinHoltWeb\SpareChange\Models\PaymentStart;
use JustinHoltWeb\SpareChange\Models\Settings;
use JustinHoltWeb\SpareChange\Models\Subscription;

use function CraftCms\Cms\t;

/**
 * Stripe, without the SDK: Checkout (default) or the Payment Element, one-time and recurring.
 *
 * **Matching.** Every object Spare Change creates at Stripe carries our donation reference in
 * `metadata[sparechange_donation]` (and recurring ones `metadata[sparechange_subscription]`).
 * Checkout copies it to the PaymentIntent through `payment_intent_data`, and to the subscription
 * through `subscription_data`, from where Stripe repeats it on every invoice as
 * `subscription_details.metadata` (`parent.subscription_details.metadata` on newer API versions —
 * both are read). That is what lets renewals and out-of-order events find their donation.
 *
 * **Modes.** A webhook is verified against the live secret, then the test secret; whichever
 * matched decides whether the event is a test event, and the ledger refuses to let a test event
 * touch a live donation.
 *
 * **Idempotency.** Every POST carries an `Idempotency-Key` derived from the donation reference,
 * so a retried start can't open two PaymentIntents for one gift.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class Stripe extends BaseGateway
{
    // Constants
    // =========================================================================

    public const API = 'https://api.stripe.com/v1/';

    /** Pinned so response shapes don't drift under us. */
    public const API_VERSION = '2024-06-20';

    public const META_DONATION = 'sparechange_donation';

    public const META_SUBSCRIPTION = 'sparechange_subscription';

    // Public Methods
    // =========================================================================

    public function getHandle(): string
    {
        return 'stripe';
    }

    public function getName(): string
    {
        return 'Stripe';
    }

    public function getDonorLabel(): string
    {
        return t('Card', category: 'spare-change');
    }

    public function isEnabled(): bool
    {
        return $this->settings()->stripeEnabled;
    }

    public function isConfigured(bool $testMode): bool
    {
        return $this->secretKey($testMode) !== '' && $this->publishableKey($testMode) !== '';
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
        return [$this->settings()->stripeFeePercent, $this->settings()->stripeFeeFixed];
    }

    public function usesCheckout(): bool
    {
        return $this->settings()->stripeMode !== Settings::STRIPE_ELEMENTS;
    }

    public function getClientConfig(bool $testMode): array
    {
        return [
            'publishableKey' => $this->publishableKey($testMode),
            'mode' => $this->usesCheckout() ? 'checkout' : 'elements',
        ];
    }

    // Starting payments
    // -------------------------------------------------------------------------

    public function startPayment(Donation $donation, PaymentContext $context): PaymentStart
    {
        $metadata = [self::META_DONATION => (string) $donation->reference];
        $currency = strtolower($donation->currency);

        if ($this->usesCheckout()) {
            $session = $this->post('checkout/sessions', [
                'mode' => 'payment',
                'submit_type' => 'donate',
                'client_reference_id' => $donation->reference,
                'customer_email' => $donation->email,
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => $currency,
                        'unit_amount' => $donation->totalAmount,
                        'product_data' => ['name' => $context->description],
                    ],
                ]],
                'metadata' => $metadata,
                'payment_intent_data' => ['metadata' => $metadata, 'description' => $context->description],
                'success_url' => $this->withSessionPlaceholder($context->returnUrl),
                'cancel_url' => $context->cancelUrl,
            ], $context->testMode, $donation->reference.':checkout');

            return new PaymentStart(redirectUrl: $session['url'] ?? null, paymentRef: $session['id'] ?? null);
        }

        $intent = $this->post('payment_intents', [
            'amount' => $donation->totalAmount,
            'currency' => $currency,
            'automatic_payment_methods' => ['enabled' => 'true'],
            'description' => $context->description,
            'receipt_email' => $donation->email,
            'metadata' => $metadata,
        ], $context->testMode, $donation->reference.':intent');

        return new PaymentStart(
            clientSecret: $intent['client_secret'] ?? null,
            paymentRef: $intent['id'] ?? null,
            clientData: ['returnUrl' => $context->returnUrl],
        );
    }

    public function startSubscription(Donation $donation, Subscription $subscription, PaymentContext $context): PaymentStart
    {
        [$interval, $count] = $subscription->getFrequency()->interval();
        $metadata = [self::META_DONATION => (string) $donation->reference, self::META_SUBSCRIPTION => $subscription->reference];
        $currency = strtolower($subscription->currency);

        if ($this->usesCheckout()) {
            $session = $this->post('checkout/sessions', [
                'mode' => 'subscription',
                'client_reference_id' => $donation->reference,
                'customer_email' => $donation->email,
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => $currency,
                        'unit_amount' => $subscription->totalAmount,
                        'recurring' => ['interval' => $interval, 'interval_count' => $count],
                        'product_data' => ['name' => $context->description],
                    ],
                ]],
                'metadata' => $metadata,
                'subscription_data' => ['metadata' => $metadata, 'description' => $context->description],
                'success_url' => $this->withSessionPlaceholder($context->returnUrl),
                'cancel_url' => $context->cancelUrl,
            ], $context->testMode, $subscription->reference.':checkout');

            return new PaymentStart(redirectUrl: $session['url'] ?? null, paymentRef: $session['id'] ?? null);
        }

        $customer = $this->post('customers', [
            'email' => $donation->email,
            'name' => trim($donation->firstName.' '.$donation->lastName),
            'metadata' => $metadata,
        ], $context->testMode, $subscription->reference.':customer');

        $stripeSubscription = $this->post('subscriptions', [
            'customer' => $customer['id'] ?? '',
            'items' => [[
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $subscription->totalAmount,
                    'recurring' => ['interval' => $interval, 'interval_count' => $count],
                    'product' => $this->productId($context->testMode),
                ],
            ]],
            'payment_behavior' => 'default_incomplete',
            'payment_settings' => ['save_default_payment_method' => 'on_subscription'],
            'description' => $context->description,
            'metadata' => $metadata,
            'expand' => ['latest_invoice.payment_intent'],
        ], $context->testMode, $subscription->reference.':subscription');

        return new PaymentStart(
            clientSecret: $stripeSubscription['latest_invoice']['payment_intent']['client_secret'] ?? null,
            paymentRef: $stripeSubscription['latest_invoice']['payment_intent']['id'] ?? null,
            subscriptionRef: $stripeSubscription['id'] ?? null,
            customerRef: $customer['id'] ?? null,
            clientData: ['returnUrl' => $context->returnUrl],
        );
    }

    public function completeReturn(Donation $donation, array $query): array
    {
        $sessionId = $query['session_id'] ?? null;
        $intentId = $query['payment_intent'] ?? null;

        // Only ever look up the object this donation was started with; a query string naming any
        // other session or intent proves nothing about *this* gift.
        if (is_string($sessionId) && $sessionId !== '' && $sessionId === $donation->paymentRef) {
            $session = $this->get('checkout/sessions/'.rawurlencode($sessionId), $donation->testMode);

            return $this->belongsTo($session, $donation) ? $this->fromCheckoutSession($session, $donation->testMode, GatewayEvent::SOURCE_API) : [];
        }

        if (is_string($intentId) && $intentId !== '' && $intentId === $donation->paymentRef && $donation->subscriptionId === null) {
            $intent = $this->get('payment_intents/'.rawurlencode($intentId), $donation->testMode);

            return $this->belongsTo($intent, $donation) ? $this->fromPaymentIntent($intent, $donation->testMode, GatewayEvent::SOURCE_API) : [];
        }

        return [];
    }

    public function fetchPayment(Donation $donation): array
    {
        if ($donation->paymentRef === null) {
            return [];
        }

        if (str_starts_with($donation->paymentRef, 'cs_')) {
            return $this->completeReturn($donation, ['session_id' => $donation->paymentRef]);
        }

        if (str_starts_with($donation->paymentRef, 'pi_') && $donation->subscriptionId === null) {
            return $this->completeReturn($donation, ['payment_intent' => $donation->paymentRef]);
        }

        return [];
    }

    // Refunds & cancellations
    // -------------------------------------------------------------------------

    public function refund(Donation $donation, ?int $amount = null): array
    {
        $intent = $donation->transactionRef !== null && str_starts_with($donation->transactionRef, 'pi_')
            ? $donation->transactionRef
            : ($donation->paymentRef !== null && str_starts_with($donation->paymentRef, 'pi_') ? $donation->paymentRef : null);

        if ($intent === null) {
            throw new \RuntimeException('This donation has no Stripe PaymentIntent to refund.');
        }

        $params = ['payment_intent' => $intent, 'metadata' => [self::META_DONATION => (string) $donation->reference]];

        if ($amount !== null) {
            $params['amount'] = $amount;
        }

        $refund = $this->post('refunds', $params, $donation->testMode, $donation->reference.':refund:'.($amount ?? 'all').':'.$donation->refundedAmount);

        if (($refund['status'] ?? '') === 'failed' || ($refund['status'] ?? '') === 'canceled') {
            throw new \RuntimeException('Stripe refused the refund.');
        }

        // The Refund object carries only its own amount; the cumulative figure the ledger wants
        // comes from the charge, which the charge.refunded webhook will also report.
        return [$this->event(EventType::Refunded, $donation->testMode, [
            'source' => GatewayEvent::SOURCE_API,
            'donationReference' => $donation->reference,
            'paymentRef' => $intent,
            'transactionRef' => $donation->transactionRef,
            'amount' => $donation->refundedAmount + (int) ($refund['amount'] ?? 0),
            'currency' => strtoupper((string) ($refund['currency'] ?? $donation->currency)),
        ])];
    }

    public function cancelSubscription(Subscription $subscription): array
    {
        if ($subscription->gatewaySubscriptionRef === null) {
            throw new \RuntimeException('This recurring gift has no Stripe subscription.');
        }

        $result = $this->request('DELETE', 'subscriptions/'.rawurlencode($subscription->gatewaySubscriptionRef), [], $subscription->testMode);

        return $this->fromSubscription($result, $subscription->testMode, GatewayEvent::SOURCE_API);
    }

    // Webhooks
    // -------------------------------------------------------------------------

    public function verifyWebhook(string $body, array $headers): array
    {
        $header = $headers['stripe-signature'] ?? '';
        $secrets = array_filter([
            'live' => Settings::env($this->settings()->stripeWebhookSecret),
            'test' => Settings::env($this->settings()->stripeTestWebhookSecret),
        ]);

        if ($secrets === []) {
            throw new WebhookVerificationException('Stripe webhooks are not configured: set a signing secret.', 403);
        }

        if ($header === '') {
            throw new WebhookVerificationException('Missing Stripe-Signature header.');
        }

        $last = null;

        foreach ($secrets as $mode => $secret) {
            try {
                StripeSignature::verify($body, $header, $secret, $this->settings()->stripeWebhookTolerance);
            } catch (WebhookVerificationException $e) {
                $last = $e;

                continue;
            }

            $payload = json_decode($body, true);

            if (! is_array($payload) || ! isset($payload['id'], $payload['type'])) {
                throw new WebhookVerificationException('Signed, but not a Stripe event.');
            }

            // The secret that verified it decides the mode. A payload claiming the other mode is
            // a misconfigured endpoint at best.
            $testMode = $mode === 'test';

            if (array_key_exists('livemode', $payload) && (bool) $payload['livemode'] === $testMode) {
                throw new WebhookVerificationException('Event mode does not match the secret that signed it.');
            }

            return ['payload' => $payload, 'testMode' => $testMode];
        }

        throw $last ?? new WebhookVerificationException('Signature does not match.');
    }

    public function getWebhookEventId(array $payload): ?string
    {
        return isset($payload['id']) && is_string($payload['id']) ? $payload['id'] : null;
    }

    public function getWebhookEventType(array $payload): string
    {
        return (string) ($payload['type'] ?? '');
    }

    public function normalizeWebhook(array $payload, bool $testMode): array
    {
        $object = $payload['data']['object'] ?? null;

        if (! is_array($object)) {
            return [];
        }

        $events = match ((string) ($payload['type'] ?? '')) {
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed' => $this->fromCheckoutSession($object, $testMode, GatewayEvent::SOURCE_WEBHOOK, (string) $payload['type']),
            'payment_intent.succeeded',
            'payment_intent.processing',
            'payment_intent.payment_failed' => $this->fromPaymentIntent($object, $testMode, GatewayEvent::SOURCE_WEBHOOK),
            'charge.refunded' => $this->fromCharge($object, $testMode),
            'charge.dispute.created',
            'charge.dispute.closed' => $this->fromDispute($object, $testMode, (string) $payload['type']),
            'invoice.paid',
            'invoice.payment_succeeded' => $this->fromInvoice($object, $testMode, true),
            'invoice.payment_failed' => $this->fromInvoice($object, $testMode, false),
            'customer.subscription.created',
            'customer.subscription.updated',
            'customer.subscription.deleted',
            'customer.subscription.paused',
            'customer.subscription.resumed' => $this->fromSubscription($object, $testMode, GatewayEvent::SOURCE_WEBHOOK),
            default => [],
        };

        $occurredAt = self::date($payload['created'] ?? null);

        foreach ($events as $event) {
            $event->occurredAt ??= $occurredAt;
        }

        return $events;
    }

    // Normalisers (public for the test suite's fixtures)
    // -------------------------------------------------------------------------

    /**
     * @return GatewayEvent[]
     */
    public function fromCheckoutSession(array $session, bool $testMode, string $source, string $type = 'checkout.session.completed'): array
    {
        $metadata = (array) ($session['metadata'] ?? []);
        $base = [
            'source' => $source,
            'donationReference' => $metadata[self::META_DONATION] ?? ($session['client_reference_id'] ?? null),
            'subscriptionReference' => $metadata[self::META_SUBSCRIPTION] ?? null,
            'customerRef' => is_string($session['customer'] ?? null) ? $session['customer'] : null,
            'email' => $session['customer_details']['email'] ?? ($session['customer_email'] ?? null),
        ];

        if (($session['mode'] ?? '') === 'subscription') {
            $subscriptionId = is_array($session['subscription'] ?? null) ? ($session['subscription']['id'] ?? null) : ($session['subscription'] ?? null);

            // The payment itself arrives as invoice.paid; the session only links the two.
            return is_string($subscriptionId) && ($session['status'] ?? '') === 'complete'
                ? [$this->event(EventType::SubscriptionLinked, $testMode, $base + ['subscriptionRef' => $subscriptionId, 'paymentRef' => $session['id'] ?? null])]
                : [];
        }

        $intent = is_array($session['payment_intent'] ?? null) ? ($session['payment_intent']['id'] ?? null) : ($session['payment_intent'] ?? null);
        $props = $base + [
            'paymentRef' => $session['id'] ?? null,
            'transactionRef' => is_string($intent) ? $intent : null,
            'amount' => isset($session['amount_total']) ? (int) $session['amount_total'] : null,
            'currency' => isset($session['currency']) ? strtoupper((string) $session['currency']) : null,
        ];

        if ($type === 'checkout.session.async_payment_failed') {
            return [$this->event(EventType::PaymentFailed, $testMode, $props + ['message' => 'The payment did not clear.'])];
        }

        return match ((string) ($session['payment_status'] ?? '')) {
            'paid', 'no_payment_required' => [$this->event(EventType::PaymentSucceeded, $testMode, $props)],
            'unpaid' => ($session['status'] ?? '') === 'complete' ? [$this->event(EventType::PaymentProcessing, $testMode, $props)] : [],
            default => [],
        };
    }

    /**
     * @return GatewayEvent[]
     */
    public function fromPaymentIntent(array $intent, bool $testMode, string $source): array
    {
        $metadata = (array) ($intent['metadata'] ?? []);

        // Intents Stripe made for subscription invoices carry none of our metadata; their money
        // is reported by invoice.paid, which does.
        if (! isset($metadata[self::META_DONATION])) {
            return [];
        }

        $props = [
            'source' => $source,
            'donationReference' => $metadata[self::META_DONATION],
            'paymentRef' => $intent['id'] ?? null,
            'transactionRef' => $intent['id'] ?? null,
            'currency' => isset($intent['currency']) ? strtoupper((string) $intent['currency']) : null,
            'customerRef' => is_string($intent['customer'] ?? null) ? $intent['customer'] : null,
        ];

        return match ((string) ($intent['status'] ?? '')) {
            'succeeded' => [$this->event(EventType::PaymentSucceeded, $testMode, $props + ['amount' => (int) ($intent['amount_received'] ?? $intent['amount'] ?? 0)])],
            'processing' => [$this->event(EventType::PaymentProcessing, $testMode, $props + ['amount' => (int) ($intent['amount'] ?? 0)])],
            'requires_payment_method', 'canceled' => isset($intent['last_payment_error']) || ($intent['status'] ?? '') === 'canceled'
                ? [$this->event(EventType::PaymentFailed, $testMode, $props + [
                    'amount' => (int) ($intent['amount'] ?? 0),
                    'message' => (string) ($intent['last_payment_error']['message'] ?? $intent['cancellation_reason'] ?? 'The payment failed.'),
                ])]
                : [],
            default => [],
        };
    }

    /**
     * @return GatewayEvent[]
     */
    public function fromCharge(array $charge, bool $testMode): array
    {
        $intent = is_array($charge['payment_intent'] ?? null) ? ($charge['payment_intent']['id'] ?? null) : ($charge['payment_intent'] ?? null);
        $metadata = (array) ($charge['metadata'] ?? []);

        return [$this->event(EventType::Refunded, $testMode, [
            'donationReference' => $metadata[self::META_DONATION] ?? null,
            'paymentRef' => is_string($intent) ? $intent : null,
            'transactionRef' => is_string($intent) ? $intent : null,
            // Cumulative, so a second delivery or an out-of-order one can't over-refund.
            'amount' => (int) ($charge['amount_refunded'] ?? 0),
            'currency' => isset($charge['currency']) ? strtoupper((string) $charge['currency']) : null,
        ])];
    }

    /**
     * @return GatewayEvent[]
     */
    public function fromDispute(array $dispute, bool $testMode, string $type): array
    {
        $intent = is_array($dispute['payment_intent'] ?? null) ? ($dispute['payment_intent']['id'] ?? null) : ($dispute['payment_intent'] ?? null);
        $props = [
            'paymentRef' => is_string($intent) ? $intent : null,
            'transactionRef' => is_string($intent) ? $intent : null,
            'amount' => (int) ($dispute['amount'] ?? 0),
            'currency' => isset($dispute['currency']) ? strtoupper((string) $dispute['currency']) : null,
            'message' => (string) ($dispute['reason'] ?? ''),
        ];

        if ($type === 'charge.dispute.created') {
            return [$this->event(EventType::DisputeOpened, $testMode, $props)];
        }

        // Closed: "won" restores the gift, "lost" means the money went back.
        return [$this->event(EventType::DisputeClosed, $testMode, $props + ['message' => (string) ($dispute['status'] ?? '')])];
    }

    /**
     * @return GatewayEvent[]
     */
    public function fromInvoice(array $invoice, bool $testMode, bool $paid): array
    {
        $details = $invoice['parent']['subscription_details'] ?? ($invoice['subscription_details'] ?? []);
        $subscriptionId = $details['subscription'] ?? ($invoice['subscription'] ?? null);
        $subscriptionId = is_array($subscriptionId) ? ($subscriptionId['id'] ?? null) : $subscriptionId;

        if (! is_string($subscriptionId) || $subscriptionId === '') {
            return [];
        }

        $metadata = (array) ($details['metadata'] ?? []);
        $intent = is_array($invoice['payment_intent'] ?? null) ? ($invoice['payment_intent']['id'] ?? null) : ($invoice['payment_intent'] ?? null);
        $line = $invoice['lines']['data'][0] ?? [];
        $props = [
            'donationReference' => $metadata[self::META_DONATION] ?? null,
            'subscriptionReference' => $metadata[self::META_SUBSCRIPTION] ?? null,
            'subscriptionRef' => $subscriptionId,
            'paymentRef' => is_string($intent) ? $intent : null,
            'transactionRef' => $invoice['id'] ?? null,
            'customerRef' => is_string($invoice['customer'] ?? null) ? $invoice['customer'] : null,
            'email' => $invoice['customer_email'] ?? null,
            'currency' => isset($invoice['currency']) ? strtoupper((string) $invoice['currency']) : null,
            'isFirstPayment' => isset($invoice['billing_reason']) ? $invoice['billing_reason'] === 'subscription_create' : null,
            'nextPaymentAt' => self::date($line['period']['end'] ?? null),
        ];

        if (! $paid) {
            return [$this->event(EventType::SubscriptionPaymentFailed, $testMode, $props + [
                'amount' => (int) ($invoice['amount_due'] ?? 0),
                'message' => 'A recurring payment failed.',
            ])];
        }

        if ((int) ($invoice['amount_paid'] ?? 0) <= 0) {
            return [];
        }

        return [$this->event(EventType::SubscriptionPayment, $testMode, $props + ['amount' => (int) $invoice['amount_paid']])];
    }

    /**
     * @return GatewayEvent[]
     */
    public function fromSubscription(array $subscription, bool $testMode, string $source): array
    {
        if (! isset($subscription['id'])) {
            return [];
        }

        $status = match ((string) ($subscription['status'] ?? '')) {
            'active', 'trialing' => 'active',
            'past_due', 'unpaid' => 'pastDue',
            'paused' => 'paused',
            'canceled' => 'cancelled',
            'incomplete_expired' => 'expired',
            'incomplete' => 'pending',
            default => null,
        };

        if (($subscription['pause_collection'] ?? null) !== null && $status === 'active') {
            $status = 'paused';
        }

        if ($status === null) {
            return [];
        }

        $metadata = (array) ($subscription['metadata'] ?? []);

        return [$this->event(EventType::SubscriptionStatus, $testMode, [
            'source' => $source,
            'subscriptionRef' => (string) $subscription['id'],
            'subscriptionStatus' => $status,
            'donationReference' => $metadata[self::META_DONATION] ?? null,
            'subscriptionReference' => $metadata[self::META_SUBSCRIPTION] ?? null,
            'customerRef' => is_string($subscription['customer'] ?? null) ? $subscription['customer'] : null,
            'nextPaymentAt' => self::date($subscription['current_period_end'] ?? ($subscription['items']['data'][0]['current_period_end'] ?? null)),
        ])];
    }

    // Private Methods
    // =========================================================================

    private function secretKey(bool $testMode): string
    {
        return Settings::env($testMode ? $this->settings()->stripeTestSecretKey : $this->settings()->stripeSecretKey);
    }

    private function publishableKey(bool $testMode): string
    {
        return Settings::env($testMode ? $this->settings()->stripeTestPublishableKey : $this->settings()->stripePublishableKey);
    }

    /** Stripe substitutes `{CHECKOUT_SESSION_ID}` into the success URL itself. */
    private function withSessionPlaceholder(string $url): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').'session_id={CHECKOUT_SESSION_ID}';
    }

    /** Whether a Stripe object's metadata names this donation. */
    private function belongsTo(array $object, Donation $donation): bool
    {
        $reference = $object['metadata'][self::META_DONATION] ?? ($object['client_reference_id'] ?? null);

        return is_string($reference) && $donation->reference !== null && hash_equals($donation->reference, $reference);
    }

    /** The product recurring prices hang off, created once per mode. */
    private function productId(bool $testMode): string
    {
        $key = 'product:'.($testMode ? 'test' : 'live');
        $cached = $this->cacheGet($key);

        if ($cached !== null) {
            return $cached;
        }

        $product = $this->post('products', [
            'name' => t('Recurring donation', category: 'spare-change'),
            'metadata' => ['sparechange' => '1'],
        ], $testMode, 'sparechange-product-'.($testMode ? 'test' : 'live'));

        $id = (string) ($product['id'] ?? '');

        if ($id === '') {
            throw new GatewayHttpException('Stripe did not return a product.');
        }

        $this->cacheSet($key, $id);

        return $id;
    }

    /** @return array<string,mixed> */
    private function post(string $path, array $params, bool $testMode, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', $path, self::compact($params), $testMode, $idempotencyKey);
    }

    /** @return array<string,mixed> */
    private function get(string $path, bool $testMode): array
    {
        return $this->request('GET', $path, [], $testMode);
    }

    /** @return array<string,mixed> */
    private function request(string $method, string $path, array $params, bool $testMode, ?string $idempotencyKey = null): array
    {
        $secret = $this->secretKey($testMode);

        if ($secret === '') {
            throw new GatewayHttpException('Stripe is not configured for '.($testMode ? 'test' : 'live').' mode.');
        }

        $headers = [
            'Authorization' => 'Bearer '.$secret,
            'Stripe-Version' => self::API_VERSION,
        ];

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = 'sparechange-'.$idempotencyKey;
        }

        $options = ['headers' => $headers];

        if ($params !== []) {
            $options['form'] = $params;
        }

        $response = $this->transport()->request($method, self::API.$path, $options);

        return $this->decode($response);
    }

    /** @return array<string,mixed> */
    private function decode(HttpResponse $response): array
    {
        $data = $response->json();

        if (! $response->isOk()) {
            // Stripe's message is meant for developers and never contains the key.
            throw new GatewayHttpException('Stripe: '.(string) ($data['error']['message'] ?? 'HTTP '.$response->status), $response);
        }

        return $data;
    }

    /** Drops nulls so they aren't sent as empty strings. */
    private static function compact(array $params): array
    {
        foreach ($params as $key => $value) {
            if ($value === null || $value === '') {
                unset($params[$key]);
            } elseif (is_array($value)) {
                $params[$key] = self::compact($value);
            } elseif (is_bool($value)) {
                $params[$key] = $value ? 'true' : 'false';
            }
        }

        return $params;
    }
}
