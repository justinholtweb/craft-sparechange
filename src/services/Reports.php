<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use DateTimeZone;
use justinholtweb\sparechange\enums\DonationStatus;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

/**
 * Fundraising numbers, in the base currency.
 *
 * Everything reads `sparechange_donations` with test donations excluded and "counting" meaning
 * paid, partially refunded or disputed. Gross is the gifts as made; refunds are their
 * base-currency share; net is what's left. Covered fees are reported separately because they were
 * never the charity's money.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Reports extends Component
{
    // Public Methods
    // =========================================================================

    /**
     * The headline numbers for a period.
     *
     * @return array<string,int|float>
     */
    public function summary(DateTime $from, DateTime $to): array
    {
        $base = $this->base($from, $to);

        $row = (clone $base)
            ->select([
                'count' => 'COUNT(*)',
                'gross' => 'COALESCE(SUM([[baseAmount]]), 0)',
                'net' => Plugin::getInstance()->donors->netBaseExpression(),
                'fees' => 'COALESCE(SUM(ROUND([[feeAmount]] * 1.0 * [[baseAmount]] / CASE WHEN [[amount]] > 0 THEN [[amount]] ELSE 1 END)), 0)',
                'donors' => 'COUNT(DISTINCT [[donorId]])',
                'recurring' => "COALESCE(SUM(CASE WHEN [[frequency]] <> 'once' THEN 1 ELSE 0 END), 0)",
            ])
            ->andWhere(['paymentStatus' => array_merge(DonationStatus::countingValues(), [DonationStatus::Refunded->value])])
            ->one();

        $gross = (int)($row['gross'] ?? 0);
        $net = (int)($row['net'] ?? 0);
        $count = (int)($row['count'] ?? 0);

        $newDonors = (int)(new Query())
            ->from(Table::DONORS)
            ->where(['>=', 'firstDonationAt', Db::prepareDateForDb($from)])
            ->andWhere(['<', 'firstDonationAt', Db::prepareDateForDb($to)])
            ->count();

        return [
            'count' => $count,
            'gross' => $gross,
            'refunds' => max(0, $gross - $net),
            'net' => $net,
            'fees' => (int)($row['fees'] ?? 0),
            'average' => $count > 0 ? (int)round($gross / $count) : 0,
            'donors' => (int)($row['donors'] ?? 0),
            'newDonors' => $newDonors,
            'recurring' => (int)($row['recurring'] ?? 0),
            'mrr' => Plugin::getInstance()->subscriptions->getMonthlyRecurring(),
            'retention' => $this->retention($from, $to),
        ];
    }

    /**
     * Net raised grouped by a column (`campaignId`, `fundUid`, `gateway`, `frequency`).
     *
     * @return array<int,array{key:mixed,net:int,count:int}>
     */
    public function breakdown(string $column, DateTime $from, DateTime $to): array
    {
        if (!in_array($column, ['campaignId', 'fundUid', 'gateway', 'frequency', 'currency'], true)) {
            throw new \InvalidArgumentException("Can't group by $column.");
        }

        $rows = $this->base($from, $to)
            ->select(['key' => "[[$column]]", 'net' => Plugin::getInstance()->donors->netBaseExpression(), 'count' => 'COUNT(*)'])
            ->andWhere(['paymentStatus' => DonationStatus::countingValues()])
            ->groupBy(["[[$column]]"])
            ->orderBy(['net' => SORT_DESC])
            ->all();

        return array_map(static fn(array $r) => ['key' => $r['key'], 'net' => (int)$r['net'], 'count' => (int)$r['count']], $rows);
    }

    /**
     * Net raised per month in the system time zone, oldest first, every month present.
     *
     * Grouped in PHP: month-truncation isn't spelled the same on MySQL and Postgres.
     *
     * @return array<string,int> 'Y-m' => net
     */
    public function monthly(DateTime $from, DateTime $to): array
    {
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        $months = [];
        $cursor = (clone $from)->setTimezone($zone)->modify('first day of this month')->setTime(0, 0);
        $end = (clone $to)->setTimezone($zone);

        while ($cursor < $end) {
            $months[$cursor->format('Y-m')] = 0;
            $cursor->modify('+1 month');
        }

        $rows = $this->base($from, $to)
            ->select(['paidAt', 'baseAmount', 'totalAmount', 'refundedAmount'])
            ->andWhere(['paymentStatus' => DonationStatus::countingValues()])
            ->all();

        foreach ($rows as $row) {
            $key = (new DateTime((string)$row['paidAt'], new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m');
            $net = (int)$row['refundedAmount'] > 0 && (int)$row['totalAmount'] > 0
                ? (int)round((int)$row['baseAmount'] * ((int)$row['totalAmount'] - (int)$row['refundedAmount']) / (int)$row['totalAmount'])
                : (int)$row['baseAmount'];

            if (array_key_exists($key, $months)) {
                $months[$key] += $net;
            }
        }

        return $months;
    }

    /**
     * Of the donors who gave in the equivalent previous period, the share who gave again in this
     * one. Null when there's no previous period to compare.
     */
    public function retention(DateTime $from, DateTime $to): ?float
    {
        $length = $to->getTimestamp() - $from->getTimestamp();
        $previousFrom = (new DateTime())->setTimestamp($from->getTimestamp() - $length);

        $previous = $this->donorIds($previousFrom, $from);

        if ($previous === []) {
            return null;
        }

        $current = $this->donorIds($from, $to);

        return round(count(array_intersect($previous, $current)) * 100 / count($previous), 1);
    }

    /**
     * Gift Aid claim rows (Pro): one per eligible donation in the period, in HMRC's schedule order.
     *
     * @return array<int,array<string,string>>
     */
    public function giftAidRows(DateTime $from, DateTime $to): array
    {
        $rows = $this->base($from, $to)
            ->select(['firstName', 'lastName', 'address', 'paidAt', 'amount', 'currency', 'reference'])
            ->andWhere(['giftAid' => true, 'currency' => 'GBP', 'paymentStatus' => [DonationStatus::Paid->value]])
            ->andWhere(['anonymizedAt' => null])
            ->orderBy(['paidAt' => SORT_ASC])
            ->all();

        $out = [];

        foreach ($rows as $row) {
            $address = json_decode((string)$row['address'], true) ?: [];
            $out[] = [
                'Title' => '',
                'First name' => (string)$row['firstName'],
                'Last name' => (string)$row['lastName'],
                'House name or number' => (string)($address['line1'] ?? ''),
                'Postcode' => strtoupper((string)($address['postalCode'] ?? '')),
                'Aggregated donations' => '',
                'Sponsored event' => 'No',
                'Donation date' => (new DateTime((string)$row['paidAt'], new DateTimeZone('UTC')))->format('d/m/y'),
                'Amount' => \justinholtweb\sparechange\helpers\Money::toDecimal((int)$row['amount'], 'GBP'),
                'Reference' => (string)$row['reference'],
            ];
        }

        return $out;
    }

    // Private Methods
    // =========================================================================

    private function base(DateTime $from, DateTime $to): Query
    {
        return (new Query())
            ->from(Table::DONATIONS)
            ->where(['testMode' => false])
            ->andWhere(['>=', 'paidAt', Db::prepareDateForDb($from)])
            ->andWhere(['<', 'paidAt', Db::prepareDateForDb($to)]);
    }

    /** @return int[] */
    private function donorIds(DateTime $from, DateTime $to): array
    {
        return array_map('intval', $this->base($from, $to)
            ->select(['donorId'])
            ->distinct()
            ->andWhere(['paymentStatus' => DonationStatus::countingValues()])
            ->andWhere(['not', ['donorId' => null]])
            ->column());
    }
}
