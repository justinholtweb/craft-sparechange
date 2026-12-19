<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Enums;

use function CraftCms\Cms\t;

/**
 * How often a gift repeats. Everything but `once` is Pro (recurring giving).
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
enum Frequency: string
{
    case Once = 'once';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';

    public function label(): string
    {
        return match ($this) {
            self::Once => t('One time', category: 'spare-change'),
            self::Weekly => t('Weekly', category: 'spare-change'),
            self::Monthly => t('Monthly', category: 'spare-change'),
            self::Quarterly => t('Quarterly', category: 'spare-change'),
            self::Yearly => t('Yearly', category: 'spare-change'),
        };
    }

    public function isRecurring(): bool
    {
        return $this !== self::Once;
    }

    /**
     * The gateway's interval and count: Stripe's `recurring[interval]` + `interval_count`, PayPal's
     * `interval_unit` + `interval_count`.
     *
     * @return array{0:string,1:int}
     */
    public function interval(): array
    {
        return match ($this) {
            self::Weekly => ['week', 1],
            self::Monthly, self::Once => ['month', 1],
            self::Quarterly => ['month', 3],
            self::Yearly => ['year', 1],
        };
    }

    /** How many of these make a year, for "monthly recurring revenue" style reporting. */
    public function perYear(): int
    {
        return match ($this) {
            self::Once => 0,
            self::Weekly => 52,
            self::Monthly => 12,
            self::Quarterly => 4,
            self::Yearly => 1,
        };
    }

    /** @return array<string,string> */
    public static function options(bool $includeOnce = true): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            if ($includeOnce || $case !== self::Once) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }
}
