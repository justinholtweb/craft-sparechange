<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\enums;

use Craft;

/**
 * A recurring gift's state, mirrored from the gateway — never decided locally.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
enum SubscriptionStatus: string
{
    /** Created at the gateway; the first payment has not arrived. */
    case Pending = 'pending';
    case Active = 'active';
    /** A renewal failed and the gateway is retrying. */
    case PastDue = 'pastDue';
    case Paused = 'paused';
    case Cancelled = 'cancelled';
    /** The gateway gave up or the schedule ran out. */
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Pending => Craft::t('spare-change', 'Pending'),
            self::Active => Craft::t('spare-change', 'Active'),
            self::PastDue => Craft::t('spare-change', 'Past due'),
            self::Paused => Craft::t('spare-change', 'Paused'),
            self::Cancelled => Craft::t('spare-change', 'Cancelled'),
            self::Expired => Craft::t('spare-change', 'Expired'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'orange',
            self::Active => 'green',
            self::PastDue => 'red',
            self::Paused => 'gray',
            self::Cancelled, self::Expired => 'gray',
        };
    }

    public function isLive(): bool
    {
        return in_array($this, [self::Pending, self::Active, self::PastDue, self::Paused], true);
    }

    /** Statuses nothing can move a subscription out of. */
    public function isFinal(): bool
    {
        return in_array($this, [self::Cancelled, self::Expired], true);
    }

    /** @return array<string,string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
