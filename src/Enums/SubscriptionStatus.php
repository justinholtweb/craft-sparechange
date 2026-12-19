<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Enums;

use function CraftCms\Cms\t;

/**
 * A recurring gift's state, mirrored from the gateway — never decided locally.
 *
 * @author Justin Holt
 *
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
            self::Pending => t('Pending', category: 'spare-change'),
            self::Active => t('Active', category: 'spare-change'),
            self::PastDue => t('Past due', category: 'spare-change'),
            self::Paused => t('Paused', category: 'spare-change'),
            self::Cancelled => t('Cancelled', category: 'spare-change'),
            self::Expired => t('Expired', category: 'spare-change'),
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
