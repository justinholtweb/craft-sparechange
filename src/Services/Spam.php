<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use DateTime;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Enums\EventType;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Support\Signing;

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
 *
 * @since 5.0.0
 */
class Spam
{
    // Constants
    // =========================================================================

    public const HONEYPOT = 'sc-website';

    public const TIMESTAMP = 'sc-ts';

    // Public Methods
    // =========================================================================

    public function ipHash(string $ip): string
    {
        return Signing::sign('ip:'.$ip, 64);
    }

    /** A signed render time for the form. */
    public function timestampValue(?int $time = null): string
    {
        return Crypt::encryptString((string) ($time ?? time()));
    }

    /**
     * Why a submission should be refused, or null. The reason is for the log; the donor always
     * sees the same generic message so a bot learns nothing.
     *
     * @param  array<string,mixed>  $input
     */
    public function check(array $input, string $ipHash, ?int $now = null): ?string
    {
        $settings = Plugin::getInstance()->getSettings();
        $now ??= time();

        if (trim((string) ($input[self::HONEYPOT] ?? '')) !== '') {
            return 'honeypot';
        }

        if ($settings->minSubmitSeconds > 0) {
            try {
                $signed = Crypt::decryptString((string) ($input[self::TIMESTAMP] ?? ''));
            } catch (DecryptException) {
                $signed = '';
            }

            if ($signed === '' || ! ctype_digit($signed)) {
                return 'timestamp';
            }

            $age = $now - (int) $signed;

            if ($age < $settings->minSubmitSeconds || $age > 86400) {
                return 'too fast';
            }
        }

        if ($this->isCardTesting($ipHash)) {
            return 'card testing';
        }

        if (! $this->hit($ipHash, $settings->rateLimit)) {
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

        // Atomic: two requests at once can't both read the same count and both get through.
        $key = 'spare-change:rate:'.$ipHash.':'.date('YmdH');
        Cache::add($key, 0, 3700);

        return (int) Cache::increment($key) <= $limit;
    }

    /** Whether this IP's payments have failed too often in the last hour. */
    public function isCardTesting(string $ipHash): bool
    {
        $threshold = Plugin::getInstance()->getSettings()->cardTestingThreshold;

        if ($threshold <= 0) {
            return false;
        }

        $failures = DB::table(Tables::DONATION_EVENTS.' as e')
            ->join(Tables::DONATIONS.' as d', 'd.id', '=', 'e.donationId')
            ->where('d.ipHash', $ipHash)
            ->where('e.type', EventType::PaymentFailed->value)
            ->where('e.dateCreated', '>=', Sql::date(new DateTime()->modify('-1 hour')))
            ->count();

        return (int) $failures >= $threshold;
    }
}
