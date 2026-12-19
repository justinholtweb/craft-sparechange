<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use DateTime;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Enums\DonationStatus;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Plugin;

/**
 * Fundraising numbers, in the base currency.
 *
 * Everything reads `sparechange_donations` with test donations excluded and "counting" meaning
 * paid, partially refunded or disputed. Gross is the gifts as made; refunds are their
 * base-currency share; net is what's left. Covered fees are reported separately because they were
 * never the charity's money.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class Reports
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

        [$baseAmount, $fee, $amount, $donor, $frequency] = array_map(
            Sql::column(...),
            ['baseAmount', 'feeAmount', 'amount', 'donorId', 'frequency'],
        );

        $row = $base
            ->selectRaw(implode(', ', [
                'COUNT(*) as n',
                "COALESCE(SUM($baseAmount), 0) as gross",
                Plugin::getInstance()->donors->netBaseExpression().' as net',
                "COALESCE(SUM(ROUND($fee * 1.0 * $baseAmount / CASE WHEN $amount > 0 THEN $amount ELSE 1 END)), 0) as fees",
                "COUNT(DISTINCT $donor) as donors",
                "COALESCE(SUM(CASE WHEN $frequency <> 'once' THEN 1 ELSE 0 END), 0) as recurring",
            ]))
            ->whereIn('paymentStatus', array_merge(DonationStatus::countingValues(), [DonationStatus::Refunded->value]))
            ->first();

        $gross = (int) ($row->gross ?? 0);
        $net = (int) ($row->net ?? 0);
        $count = (int) ($row->n ?? 0);

        $newDonors = DB::table(Tables::DONORS)
            ->where('firstDonationAt', '>=', Sql::date($from))
            ->where('firstDonationAt', '<', Sql::date($to))
            ->count();

        return [
            'count' => $count,
            'gross' => $gross,
            'refunds' => max(0, $gross - $net),
            'net' => $net,
            'fees' => (int) ($row->fees ?? 0),
            'average' => $count > 0 ? (int) round($gross / $count) : 0,
            'donors' => (int) ($row->donors ?? 0),
            'newDonors' => $newDonors,
            'recurring' => (int) ($row->recurring ?? 0),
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
        if (! in_array($column, ['campaignId', 'fundUid', 'gateway', 'frequency', 'currency'], true)) {
            throw new InvalidArgumentException("Can't group by $column.");
        }

        // $column is one of the allowlisted names above, so it is safe to quote into the SQL.
        $quoted = Sql::column($column);

        return $this->base($from, $to)
            ->selectRaw("$quoted as grp, ".Plugin::getInstance()->donors->netBaseExpression().' as net, COUNT(*) as n')
            ->whereIn('paymentStatus', DonationStatus::countingValues())
            ->groupBy($column)
            ->orderByDesc('net')
            ->get()
            ->map(static fn (object $r) => ['key' => $r->grp, 'net' => (int) $r->net, 'count' => (int) $r->n])
            ->all();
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
        $zone = new DateTimeZone(date_default_timezone_get());
        $months = [];
        $cursor = (clone $from)->setTimezone($zone)->modify('first day of this month')->setTime(0, 0);
        $end = (clone $to)->setTimezone($zone);

        while ($cursor < $end) {
            $months[$cursor->format('Y-m')] = 0;
            $cursor->modify('+1 month');
        }

        $rows = $this->base($from, $to)
            ->select(['paidAt', 'baseAmount', 'totalAmount', 'refundedAmount'])
            ->whereIn('paymentStatus', DonationStatus::countingValues())
            ->get();

        foreach ($rows as $row) {
            $key = new DateTime((string) $row->paidAt, new DateTimeZone('UTC'))->setTimezone($zone)->format('Y-m');
            $net = (int) $row->refundedAmount > 0 && (int) $row->totalAmount > 0
                ? (int) round((int) $row->baseAmount * ((int) $row->totalAmount - (int) $row->refundedAmount) / (int) $row->totalAmount)
                : (int) $row->baseAmount;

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
        $previousFrom = (new DateTime)->setTimestamp($from->getTimestamp() - $length);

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
            ->where('giftAid', true)
            ->where('currency', 'GBP')
            ->where('paymentStatus', DonationStatus::Paid->value)
            ->whereNull('anonymizedAt')
            ->orderBy('paidAt')
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $address = json_decode((string) $row->address, true) ?: [];
            $out[] = [
                'Title' => '',
                'First name' => (string) $row->firstName,
                'Last name' => (string) $row->lastName,
                'House name or number' => (string) ($address['line1'] ?? ''),
                'Postcode' => strtoupper((string) ($address['postalCode'] ?? '')),
                'Aggregated donations' => '',
                'Sponsored event' => 'No',
                'Donation date' => new DateTime((string) $row->paidAt, new DateTimeZone('UTC'))->format('d/m/y'),
                'Amount' => Money::toDecimal((int) $row->amount, 'GBP'),
                'Reference' => (string) $row->reference,
            ];
        }

        return $out;
    }

    // Private Methods
    // =========================================================================

    private function base(DateTime $from, DateTime $to): Builder
    {
        return DB::table(Tables::DONATIONS)
            ->where('testMode', false)
            ->where('paidAt', '>=', Sql::date($from))
            ->where('paidAt', '<', Sql::date($to));
    }

    /** @return int[] */
    private function donorIds(DateTime $from, DateTime $to): array
    {
        return $this->base($from, $to)
            ->distinct()
            ->whereIn('paymentStatus', DonationStatus::countingValues())
            ->whereNotNull('donorId')
            ->pluck('donorId')
            ->map(static fn ($id) => (int) $id)
            ->all();
    }
}
