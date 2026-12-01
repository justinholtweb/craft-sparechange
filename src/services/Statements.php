<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use DateTime;
use DateTimeZone;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\elements\Donor;
use justinholtweb\sparechange\enums\DonationStatus;
use justinholtweb\sparechange\helpers\Money;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

/**
 * Annual giving statements (Pro): one page per donor per calendar year, for their tax return.
 *
 * The year is the site's calendar year (system time zone), so a gift made at 11pm on 31 December
 * in Chicago belongs to that year even though it is already January in UTC. Amounts are what the
 * donor was charged net of refunds, per currency — a statement never converts a donor's own
 * money into another currency.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Statements extends Component
{
    // Public Methods
    // =========================================================================

    /**
     * @return array{year:int,donations:Donation[],totals:array<string,array{minor:int,formatted:string}>,count:int}
     */
    public function forDonor(Donor $donor, int $year): array
    {
        [$from, $to] = $this->range($year);

        $donations = Donation::find()
            ->donorId($donor->id)
            ->testMode(false)
            ->paymentStatus(DonationStatus::countingValues())
            ->paidAt(['and', '>= ' . $from->format(DateTime::ATOM), '< ' . $to->format(DateTime::ATOM)])
            ->orderBy(['sparechange_donations.paidAt' => SORT_ASC])
            ->all();

        $totals = [];

        foreach ($donations as $donation) {
            $totals[$donation->currency] = ($totals[$donation->currency] ?? 0) + $donation->getNetAmount();
        }

        ksort($totals);

        return [
            'year' => $year,
            'donations' => $donations,
            'totals' => array_map(fn(int $minor, string $currency) => ['minor' => $minor, 'formatted' => Money::format($minor, $currency)], $totals, array_keys($totals)),
            'count' => count($donations),
        ];
    }

    /**
     * Years a donor has statements for, newest first.
     *
     * @return int[]
     */
    public function yearsFor(Donor $donor): array
    {
        $years = [];

        foreach (Donation::find()->donorId($donor->id)->testMode(false)->paymentStatus(DonationStatus::countingValues())->all() as $donation) {
            if ($donation->paidAt !== null) {
                $years[(int)(clone $donation->paidAt)->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()))->format('Y')] = true;
            }
        }

        $years = array_keys($years);
        rsort($years);

        return $years;
    }

    /** A signed link to a donor's statement for a year. */
    public function statementUrl(Donor $donor, int $year): string
    {
        $path = trim(Plugin::getInstance()->getSettings()->portalPath, '/') . '/statement/' . $year;

        return UrlHelper::siteUrl($path, ['donor' => $donor->id, Receipts::ACCESS_PARAM => $this->accessKey((int)$donor->id, $year)]);
    }

    public function accessKey(int $donorId, int $year): string
    {
        return substr(hash_hmac('sha256', "statement:$donorId:$year", Craft::$app->getConfig()->getGeneral()->securityKey), 0, 32);
    }

    public function verifyAccess(int $donorId, int $year, mixed $key): bool
    {
        return is_string($key) && $key !== '' && hash_equals($this->accessKey($donorId, $year), $key);
    }

    /**
     * Emails every donor with gifts in `$year` a link to their statement.
     *
     * @return int donors emailed (or who would be, on a dry run)
     */
    public function sendAll(int $year, bool $dryRun = false): int
    {
        [$from, $to] = $this->range($year);

        $donorIds = (new Query())
            ->select(['donorId'])
            ->distinct()
            ->from(Table::DONATIONS)
            ->where(['testMode' => false, 'paymentStatus' => DonationStatus::countingValues()])
            ->andWhere(['not', ['donorId' => null]])
            ->andWhere(['>=', 'paidAt', Db::prepareDateForDb($from)])
            ->andWhere(['<', 'paidAt', Db::prepareDateForDb($to)])
            ->column();

        $sent = 0;

        foreach (array_chunk($donorIds, 200) as $chunk) {
            foreach (Donor::find()->id($chunk)->anonymized(false)->all() as $donor) {
                if (!$donor->email) {
                    continue;
                }

                $statement = $this->forDonor($donor, $year);

                if ($statement['count'] === 0) {
                    continue;
                }

                if (!$dryRun) {
                    Plugin::getInstance()->notifications->statement(
                        $donor,
                        $year,
                        implode(', ', array_column($statement['totals'], 'formatted')),
                        $statement['count'],
                        $this->statementUrl($donor, $year),
                    );
                }

                $sent++;
            }
        }

        return $sent;
    }

    /**
     * The year's bounds in UTC, from midnight 1 January in the system time zone.
     *
     * @return array{0:DateTime,1:DateTime}
     */
    public function range(int $year): array
    {
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        $from = (new DateTime("$year-01-01 00:00:00", $zone))->setTimezone(new DateTimeZone('UTC'));
        $to = (new DateTime(($year + 1) . '-01-01 00:00:00', $zone))->setTimezone(new DateTimeZone('UTC'));

        return [$from, $to];
    }
}
