<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use justinholtweb\sparechange\enums\EventType;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

/**
 * The public form's defences, cheapest first: a honeypot, a signed render timestamp, a per-IP
 * rate limit on starting payments, and a card-testing guard.
 *
 * Card testing is the attack that matters for a donation form: fraudsters run stolen cards
 * through $1 gifts precisely because a small donation looks innocent and nobody ships anything.
 * An IP whose payments keep failing gets no more attempts for the hour.
 *
 * IPs are never stored — only an HMAC keyed with the site's security key.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Spam extends Component
{
    // Constants
    // =========================================================================

    public const HONEYPOT = 'sc-website';
    public const TIMESTAMP = 'sc-ts';

    // Public Methods
    // =========================================================================

    public function ipHash(string $ip): string
    {
        return hash_hmac('sha256', 'ip:' . $ip, Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /** A signed render time for the form. */
    public function timestampValue(?int $time = null): string
    {
        return Craft::$app->getSecurity()->hashData((string)($time ?? time()));
    }

    /**
     * Why a submission should be refused, or null. The reason is for the log; the donor always
     * sees the same generic message so a bot learns nothing.
     *
     * @param array<string,mixed> $input
     */
    public function check(array $input, string $ipHash, ?int $now = null): ?string
    {
        $settings = Plugin::getInstance()->getSettings();
        $now ??= time();

        if (trim((string)($input[self::HONEYPOT] ?? '')) !== '') {
            return 'honeypot';
        }

        if ($settings->minSubmitSeconds > 0) {
            $signed = Craft::$app->getSecurity()->validateData((string)($input[self::TIMESTAMP] ?? ''));

            if ($signed === false || !ctype_digit($signed)) {
                return 'timestamp';
            }

            $age = $now - (int)$signed;

            if ($age < $settings->minSubmitSeconds || $age > 86400) {
                return 'too fast';
            }
        }

        if ($this->isCardTesting($ipHash)) {
            return 'card testing';
        }

        if (!$this->hit($ipHash, $settings->rateLimit)) {
            return 'rate limit';
        }

        return null;
    }

    /** Counts a start against the hourly limit; false when the limit is spent. */
    public function hit(string $ipHash, int $limit): bool
    {
        if ($limit <= 0) {
            return true;
        }

        $cache = Craft::$app->getCache();
        $key = 'spare-change:rate:' . $ipHash . ':' . date('YmdH');
        $count = (int)$cache->get($key);

        if ($count >= $limit) {
            return false;
        }

        $cache->set($key, $count + 1, 3700);

        return true;
    }

    /** Whether this IP's payments have failed too often in the last hour. */
    public function isCardTesting(string $ipHash): bool
    {
        $threshold = Plugin::getInstance()->getSettings()->cardTestingThreshold;

        if ($threshold <= 0) {
            return false;
        }

        $failures = (new Query())
            ->from(['e' => Table::DONATION_EVENTS])
            ->innerJoin(['d' => Table::DONATIONS], '[[d.id]] = [[e.donationId]]')
            ->where([
                'd.ipHash' => $ipHash,
                'e.type' => EventType::PaymentFailed->value,
            ])
            ->andWhere(['>=', 'e.dateCreated', Db::prepareDateForDb((new DateTime())->modify('-1 hour'))])
            ->count();

        return (int)$failures >= $threshold;
    }
}
