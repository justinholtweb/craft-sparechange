<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use CraftCms\Cms\Support\Str;
use DateTime;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Models\Subscription;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Support\Random;

/**
 * Recurring gifts (Pro): the local mirror of a gateway subscription.
 *
 * Nothing here charges anybody. Rows are created when a donor starts a recurring gift and from
 * then on changed only by gateway events through the ledger (or by an authenticated cancel call).
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class Subscriptions
{
    // Public Methods
    // =========================================================================

    public static function newReference(): string
    {
        return Random::reference();
    }

    public function create(Subscription $subscription): Subscription
    {
        $subscription->reference = $subscription->reference !== '' ? $subscription->reference : self::newReference();
        $subscription->uid ??= (string) Str::uuid();

        $subscription->id = Sql::insertGetId(Tables::SUBSCRIPTIONS, $this->columns($subscription) + ['uid' => $subscription->uid]);

        return $subscription;
    }

    /** Writes the given columns only. */
    public function update(int $id, array $columns): int
    {
        return Sql::update(Tables::SUBSCRIPTIONS, $columns, ['id' => $id]);
    }

    public function getById(int $id): ?Subscription
    {
        return $this->one(['id' => $id]);
    }

    public function getByReference(string $reference): ?Subscription
    {
        return $reference !== '' ? $this->one(['reference' => $reference]) : null;
    }

    public function getByGatewayRef(string $gateway, string $ref): ?Subscription
    {
        return $ref !== '' ? $this->one(['gateway' => $gateway, 'gatewaySubscriptionRef' => $ref]) : null;
    }

    /**
     * @return Subscription[]
     */
    public function getByDonor(int $donorId): array
    {
        return $this->all(['donorId' => $donorId]);
    }

    /**
     * @return Subscription[]
     */
    public function find(array $where = [], int $limit = 100, int $offset = 0): array
    {
        return $this->all($where, $limit, $offset);
    }

    public function count(array $where = []): int
    {
        return Sql::applyWhere(DB::table(Tables::SUBSCRIPTIONS), $where)->count();
    }

    /**
     * Asks the gateway to cancel, then applies what it answered.
     *
     * The local status changes because the gateway's authenticated answer said so (and the
     * webhook will say it again), never on our say-so alone.
     */
    public function cancel(Subscription $subscription): bool
    {
        $gateway = Plugin::getInstance()->gateways->getGatewayByHandle($subscription->gateway);

        if ($gateway === null || $subscription->getSubscriptionStatus()->isFinal()) {
            return false;
        }

        foreach ($gateway->cancelSubscription($subscription) as $event) {
            Plugin::getInstance()->ledger->apply($event);
        }

        return true;
    }

    /** Monthly-equivalent recurring revenue of live, non-test subscriptions, in the base currency. */
    public function getMonthlyRecurring(): int
    {
        $settings = Plugin::getInstance()->getSettings();
        $total = 0.0;

        foreach ($this->all(['status' => ['active', 'pastDue'], 'testMode' => false], 10000) as $subscription) {
            $rate = $settings->rateFor($subscription->currency) ?? '1';
            $base = Money::convert($subscription->amount, $subscription->currency, $settings->getBaseCurrency(), $rate);
            $total += $base * $subscription->getFrequency()->perYear() / 12;
        }

        return (int) round($total);
    }

    // Private Methods
    // =========================================================================

    private function one(array $where): ?Subscription
    {
        $row = Sql::applyWhere(DB::table(Tables::SUBSCRIPTIONS), $where)->first();

        return $row !== null ? new Subscription((array) $row) : null;
    }

    /** @return Subscription[] */
    private function all(array $where, int $limit = 100, int $offset = 0): array
    {
        return Sql::applyWhere(DB::table(Tables::SUBSCRIPTIONS), $where)
            ->orderByDesc('dateCreated')
            ->orderByDesc('id')
            ->limit($limit)
            ->offset($offset)
            ->get()
            ->map(static fn (object $row) => new Subscription((array) $row))
            ->all();
    }

    /** @return array<string,mixed> */
    private function columns(Subscription $s): array
    {
        return [
            'reference' => $s->reference,
            'gateway' => $s->gateway,
            'gatewaySubscriptionRef' => $s->gatewaySubscriptionRef,
            'status' => $s->status,
            'testMode' => $s->testMode,
            'donorId' => $s->donorId,
            'campaignId' => $s->campaignId,
            'initialDonationId' => $s->initialDonationId,
            'formUid' => $s->formUid,
            'fundUid' => $s->fundUid,
            'frequency' => $s->frequency,
            'currency' => $s->currency,
            'amount' => $s->amount,
            'feeAmount' => $s->feeAmount,
            'totalAmount' => $s->totalAmount,
            'renewalCount' => $s->renewalCount,
            'failureCount' => $s->failureCount,
            'startedAt' => Sql::date($s->startedAt),
            'lastPaymentAt' => Sql::date($s->lastPaymentAt),
            'nextPaymentAt' => Sql::date($s->nextPaymentAt),
            'cancelledAt' => Sql::date($s->cancelledAt),
        ];
    }

    /** Now, for the ledger's timestamps. */
    public static function now(): string
    {
        return (string) Sql::date(new DateTime);
    }
}
