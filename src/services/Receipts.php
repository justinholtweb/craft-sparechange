<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use DateTime;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

/**
 * Receipt numbers and the signed links donors reach their receipts by.
 *
 * **Numbering.** `{prefix}{year}-{number}` (`SC-2026-00042`), or `{prefix}{number}` without the
 * yearly reset. A number is drawn *inside* the pending → paid transition, from a counter row
 * incremented by a single `UPDATE` in the same transaction: the row lock serialises concurrent
 * payments, and because abandoned checkouts never draw one, the sequence has no gaps. Test-mode
 * donations draw from a separate `TEST-` sequence so they can't leave holes in the live one.
 *
 * **Links.** A receipt URL carries an HMAC of the reference keyed with the site's security key
 * (`?access=…`), so it can be emailed and bookmarked without an account and can't be guessed.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Receipts extends Component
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
        if ((new Query())->from(Table::RECEIPT_COUNTERS)->where(['scope' => $scope])->exists()) {
            return;
        }

        try {
            Db::insert(Table::RECEIPT_COUNTERS, ['scope' => $scope, 'counter' => 0]);
        } catch (\yii\db\IntegrityException) {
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
        $db = Craft::$app->getDb();

        $db->createCommand()
            ->update(Table::RECEIPT_COUNTERS, ['counter' => new \yii\db\Expression('[[counter]] + 1')], ['scope' => $scope])
            ->execute();

        $number = (int)(new Query())->select(['counter'])->from(Table::RECEIPT_COUNTERS)->where(['scope' => $scope])->scalar($db);

        return ($testMode ? 'TEST-' : '')
            . $settings->receiptPrefix
            . ($settings->receiptYearly ? $paidAt->format('Y') . '-' : '')
            . str_pad((string)$number, max(1, $settings->receiptPadding), '0', STR_PAD_LEFT);
    }

    /** The HMAC that unlocks a donation's receipt page. */
    public function accessKey(string $reference): string
    {
        return substr(hash_hmac('sha256', 'receipt:' . $reference, Craft::$app->getConfig()->getGeneral()->securityKey), 0, 32);
    }

    public function verifyAccess(string $reference, mixed $key): bool
    {
        return is_string($key) && $key !== '' && hash_equals($this->accessKey($reference), $key);
    }

    /** The donor's thank-you / receipt page. */
    public function receiptUrl(Donation $donation, array $params = []): string
    {
        $path = trim(Plugin::getInstance()->getSettings()->donationPath, '/') . '/' . $donation->reference;

        return UrlHelper::siteUrl($path, [self::ACCESS_PARAM => $this->accessKey((string)$donation->reference)] + $params);
    }

    /** The print-ready receipt. */
    public function printUrl(Donation $donation): string
    {
        return $this->receiptUrl($donation, ['print' => 1]);
    }
}
