<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Enums;

use function CraftCms\Cms\t;

/**
 * What a campaign's goal counts.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
enum GoalType: string
{
    case None = 'none';
    /** Money raised, in the base currency's minor units. */
    case Amount = 'amount';
    /** Number of donations. */
    case Donations = 'donations';
    /** Number of distinct donors. */
    case Donors = 'donors';

    public function label(): string
    {
        return match ($this) {
            self::None => t('No goal', category: 'spare-change'),
            self::Amount => t('Amount raised', category: 'spare-change'),
            self::Donations => t('Number of donations', category: 'spare-change'),
            self::Donors => t('Number of donors', category: 'spare-change'),
        };
    }

    /** @return list<array{label: string, value: string}> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[] = ['label' => $case->label(), 'value' => $case->value];
        }

        return $options;
    }
}
