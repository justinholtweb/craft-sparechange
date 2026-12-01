<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use justinholtweb\sparechange\models\Subscription;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

/**
 * Recurring gifts (Pro): the local mirror of a gateway subscription.
 *
 * Nothing here charges anybody. Rows are created when a donor starts a recurring gift and from
 * then on changed only by gateway events through the ledger (or by an authenticated cancel call).
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Subscriptions extends Component
{
    // Public Methods
    // =========================================================================

    public static function newReference(): string
    {
        return StringHelper::randomStringWithChars('abcdefghijkmnpqrstuvwxyz23456789', 16);
    }

    public function create(Subscription $subscription): Subscription
    {
        $subscription->reference = $subscription->reference !== '' ? $subscription->reference : self::newReference();
        $subscription->uid ??= StringHelper::UUID();

        Db::insert(Table::SUBSCRIPTIONS, $this->columns($subscription) + ['uid' => $subscription->uid]);
        $subscription->id = (int)Craft::$app->getDb()->getLastInsertID(Table::SUBSCRIPTIONS);

        return $subscription;
    }

    /** Writes the given columns only. */
    public function update(int $id, array $columns): int
    {
        return Db::update(Table::SUBSCRIPTIONS, $columns, ['id' => $id]);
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
        return (int)(new Query())->from(Table::SUBSCRIPTIONS)->where($where)->count();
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
            $base = \justinholtweb\sparechange\helpers\Money::convert($subscription->amount, $subscription->currency, $settings->getBaseCurrency(), $rate);
            $total += $base * $subscription->getFrequency()->perYear() / 12;
        }

        return (int)round($total);
    }

    // Private Methods
    // =========================================================================

    private function one(array $where): ?Subscription
    {
        $row = (new Query())->from(Table::SUBSCRIPTIONS)->where($where)->one();

        return $row ? new Subscription($row) : null;
    }

    /** @return Subscription[] */
    private function all(array $where, int $limit = 100, int $offset = 0): array
    {
        $rows = (new Query())
            ->from(Table::SUBSCRIPTIONS)
            ->where($where)
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->offset($offset)
            ->all();

        return array_map(static fn(array $row) => new Subscription($row), $rows);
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
            'startedAt' => Db::prepareDateForDb($s->startedAt),
            'lastPaymentAt' => Db::prepareDateForDb($s->lastPaymentAt),
            'nextPaymentAt' => Db::prepareDateForDb($s->nextPaymentAt),
            'cancelledAt' => Db::prepareDateForDb($s->cancelledAt),
        ];
    }

    /** Now, for the ledger's timestamps. */
    public static function now(): string
    {
        return (string)Db::prepareDateForDb(new DateTime());
    }
}
