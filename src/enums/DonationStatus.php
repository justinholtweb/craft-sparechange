<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\enums;

use Craft;

/**
 * Where a donation's money is.
 *
 * Only {@see \justinholtweb\sparechange\services\Ledger} moves a donation between these, and only
 * along the edges in {@see self::canMoveTo()}.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
enum DonationStatus: string
{
    /** Created when the donor pressed Give; nothing has been proven yet. */
    case Pending = 'pending';
    /** The gateway accepted it but the money is still clearing (bank debits). */
    case Processing = 'processing';
    case Paid = 'paid';
    case Failed = 'failed';
    case PartiallyRefunded = 'partiallyRefunded';
    case Refunded = 'refunded';
    /** The donor's bank has opened a dispute; the money may be clawed back. */
    case Disputed = 'disputed';
    /** A pending donation nobody completed, closed by garbage collection. */
    case Abandoned = 'abandoned';

    public function label(): string
    {
        return match ($this) {
            self::Pending => Craft::t('spare-change', 'Pending'),
            self::Processing => Craft::t('spare-change', 'Processing'),
            self::Paid => Craft::t('spare-change', 'Paid'),
            self::Failed => Craft::t('spare-change', 'Failed'),
            self::PartiallyRefunded => Craft::t('spare-change', 'Partially refunded'),
            self::Refunded => Craft::t('spare-change', 'Refunded'),
            self::Disputed => Craft::t('spare-change', 'Disputed'),
            self::Abandoned => Craft::t('spare-change', 'Abandoned'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending, self::Processing => 'orange',
            self::Paid => 'green',
            self::Failed, self::Disputed => 'red',
            self::PartiallyRefunded, self::Refunded => 'blue',
            self::Abandoned => 'gray',
        };
    }

    /**
     * Whether money from this donation currently counts towards goals, totals and statements.
     *
     * A partial refund still counts (net of the refund); a dispute still counts until it is lost,
     * because the money has not left yet.
     */
    public function counts(): bool
    {
        return in_array($this, [self::Paid, self::PartiallyRefunded, self::Disputed], true);
    }

    /**
     * The statuses a donation may be marked paid from.
     *
     * `failed` is included: a Stripe PaymentIntent whose first card was declined can succeed on the
     * donor's second card, and that is the same donation.
     *
     * @return string[]
     */
    public static function payableValues(): array
    {
        return [self::Pending->value, self::Processing->value, self::Failed->value, self::Abandoned->value];
    }

    /** @return string[] */
    public static function countingValues(): array
    {
        return [self::Paid->value, self::PartiallyRefunded->value, self::Disputed->value];
    }

    /** @return string[] */
    public static function refundableValues(): array
    {
        return [self::Paid->value, self::PartiallyRefunded->value, self::Disputed->value];
    }

    /** @return array<string,string> value => label */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
