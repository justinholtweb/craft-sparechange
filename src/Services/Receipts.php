<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use DateTime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Support\Signing;

use function CraftCms\Cms\site_url;

/**
 * Receipt numbers and the signed links donors reach their receipts by.
 *
 * **Numbering.** `{prefix}{year}-{number}` (`SC-2026-00042`), or `{prefix}{number}` without the
 * yearly reset. A number is drawn *inside* the pending → paid transition, from a counter row
 * incremented by a single `UPDATE` in the same transaction: the row lock serialises concurrent
 * payments, and because abandoned checkouts never draw one, the sequence has no gaps. Test-mode
 * donations draw from a separate `TEST-` sequence so they can't leave holes in the live one.
 *
 * **Links.** A receipt URL carries an HMAC of the reference keyed with the app key (`?access=…`),
 * so it can be emailed and bookmarked without an account and can't be guessed. Links signed by
 * Spare Change 5 still open ({@see Signing}).
 */
class Receipts
{
    // Constants
    // =========================================================================

    /** Query parameter for the signed receipt link. Not `token`: Craft reserves that. */
    public const ACCESS_PARAM = 'access';

    // Public Methods
    // =========================================================================

    /** The counter scope a donation paid at `$paidAt` draws from. */
    public function scopeFor(bool $testMode, DateTime $paidAt): string
    {
        $settings = Plugin::getInstance()->getSettings();

        return ($testMode ? 'test-' : '') . ($settings->receiptYearly ? $paidAt->format('Y') : 'all');
    }

    /**
     * Makes sure the counter row exists. Called *before* the transaction that draws a number, so
     * a race on creating it can't abort that transaction on databases that abort on any error.
     */
    public function ensureCounter(string $scope): void
    {
        if (DB::table(Tables::RECEIPT_COUNTERS)->where('scope', $scope)->exists()) {
            return;
        }

        try {
            Sql::insert(Tables::RECEIPT_COUNTERS, ['scope' => $scope, 'counter' => 0]);
        } catch (UniqueConstraintViolationException) {
            // Another request created it.
        }
    }

    /**
     * Draws the next number. Must be called inside the transaction that marks the donation paid.
     */
    public function nextNumber(bool $testMode, DateTime $paidAt): string
    {
        $settings = Plugin::getInstance()->getSettings();
        $scope = $this->scopeFor($testMode, $paidAt);

        // One UPDATE takes the row lock and increments; the read in the same transaction sees it.
        DB::table(Tables::RECEIPT_COUNTERS)->where('scope', $scope)->update([
            'counter' => DB::raw(DB::getQueryGrammar()->wrap('counter').' + 1'),
            'dateUpdated' => Sql::now(),
        ]);

        $number = (int) DB::table(Tables::RECEIPT_COUNTERS)->where('scope', $scope)->value('counter');

        return ($testMode ? 'TEST-' : '')
            . $settings->receiptPrefix
            . ($settings->receiptYearly ? $paidAt->format('Y') . '-' : '')
            . str_pad((string)$number, max(1, $settings->receiptPadding), '0', STR_PAD_LEFT);
    }

    /** The HMAC that unlocks a donation's receipt page. */
    public function accessKey(string $reference): string
    {
        return Signing::sign('receipt:'.$reference);
    }

    public function verifyAccess(string $reference, mixed $key): bool
    {
        return Signing::verify('receipt:'.$reference, $key);
    }

    /**
     * The donor's thank-you / receipt page.
     *
     * @param  array<string, mixed>  $params
     */
    public function receiptUrl(Donation $donation, array $params = []): string
    {
        $path = trim(Plugin::getInstance()->getSettings()->donationPath, '/') . '/' . $donation->reference;

        return site_url($path, [self::ACCESS_PARAM => $this->accessKey((string)$donation->reference)] + $params);
    }

    /** The print-ready receipt. */
    public function printUrl(Donation $donation): string
    {
        return $this->receiptUrl($donation, ['print' => 1]);
    }
}
