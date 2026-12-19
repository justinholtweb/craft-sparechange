<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways;

use Illuminate\Database\UniqueConstraintViolationException;
use CraftCms\Cms\Support\Str;
use craft\db\Query;
use JustinHoltWeb\SpareChange\Database\Db;
use DateTime;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Gateways\Http\TransportInterface;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Models\PaymentContext;
use JustinHoltWeb\SpareChange\Models\PaymentStart;
use JustinHoltWeb\SpareChange\Models\Settings;
use JustinHoltWeb\SpareChange\Models\Subscription;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Database\Tables;
use RuntimeException;

/**
 * Shared plumbing: settings, the transport, a small persistent cache, and refusals for the things
 * a gateway doesn't do.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
abstract class BaseGateway implements GatewayInterface
{
    // Public Methods
    // =========================================================================

    public function supportsRecurring(): bool
    {
        return false;
    }

    public function supportsRefunds(): bool
    {
        return false;
    }

    public function isOffline(): bool
    {
        return false;
    }

    public function getFeeRate(): array
    {
        return [0, 0];
    }

    public function startSubscription(Donation $donation, Subscription $subscription, PaymentContext $context): PaymentStart
    {
        throw new RuntimeException($this->getName() . ' does not take recurring gifts.');
    }

    public function completeReturn(Donation $donation, array $query): array
    {
        return [];
    }

    public function verifyWebhook(string $body, array $headers): array
    {
        throw new WebhookVerificationException($this->getName() . ' does not send webhooks.', 404);
    }

    public function getWebhookEventId(array $payload): ?string
    {
        return null;
    }

    public function getWebhookEventType(array $payload): string
    {
        return '';
    }

    public function normalizeWebhook(array $payload, bool $testMode): array
    {
        return [];
    }

    public function refund(Donation $donation, ?int $amount = null): array
    {
        throw new RuntimeException($this->getName() . ' cannot refund from the control panel.');
    }

    public function cancelSubscription(Subscription $subscription): array
    {
        throw new RuntimeException($this->getName() . ' has no subscriptions to cancel.');
    }

    public function fetchPayment(Donation $donation): array
    {
        return [];
    }

    public function getClientConfig(bool $testMode): array
    {
        return [];
    }

    // Protected Methods
    // =========================================================================

    protected function settings(): Settings
    {
        return Plugin::getInstance()->getSettings();
    }

    protected function transport(): TransportInterface
    {
        return Plugin::getInstance()->gateways->getTransport();
    }

    /** Builds an event stamped with this gateway. */
    protected function event(\JustinHoltWeb\SpareChange\Enums\EventType $type, bool $testMode, array $props = []): GatewayEvent
    {
        return GatewayEvent::make($type, $this->getHandle(), $testMode, $props);
    }

    /** A value remembered across requests (PayPal plan ids, certificates). */
    protected function cacheGet(string $key): ?string
    {
        $value = (new Query())
            ->select(['value'])
            ->from(Tables::GATEWAY_CACHE)
            ->where(['gateway' => $this->getHandle(), 'cacheKey' => $key])
            ->scalar();

        return is_string($value) ? $value : null;
    }

    protected function cacheSet(string $key, string $value): void
    {
        $now = Db::date(new DateTime());
        $where = ['gateway' => $this->getHandle(), 'cacheKey' => $key];

        if ((new Query())->from(Tables::GATEWAY_CACHE)->where($where)->exists()) {
            Db::update(Tables::GATEWAY_CACHE, ['value' => $value, 'dateUpdated' => $now], $where, [], false);

            return;
        }

        try {
            Db::insert(Tables::GATEWAY_CACHE, $where + [
                'value' => $value,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => (string) Str::uuid(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request cached it first; theirs is as good as ours.
        }
    }

    /** A timestamp from the gateway (unix or ISO 8601) as a DateTime, or null. */
    protected static function date(mixed $value): ?DateTime
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (new DateTime('@' . $value))->setTimezone(new \DateTimeZone('UTC'));
        }

        if (is_string($value) && $value !== '') {
            try {
                return new DateTime($value);
            } catch (\Exception) {
                return null;
            }
        }

        return null;
    }
}
