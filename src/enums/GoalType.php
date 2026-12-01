<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\enums;

use Craft;

/**
 * What a campaign's goal counts.
 *
 * @author Justin Holt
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
            self::None => Craft::t('spare-change', 'No goal'),
            self::Amount => Craft::t('spare-change', 'Amount raised'),
            self::Donations => Craft::t('spare-change', 'Number of donations'),
            self::Donors => Craft::t('spare-change', 'Number of donors'),
        };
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
