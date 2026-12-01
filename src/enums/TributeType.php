<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\enums;

use Craft;

/**
 * A dedication on a gift (Pro).
 *
 * @author Justin Holt
 * @since 5.0.0
 */
enum TributeType: string
{
    case Honor = 'honor';
    case Memory = 'memory';

    public function label(): string
    {
        return match ($this) {
            self::Honor => Craft::t('spare-change', 'In honor of'),
            self::Memory => Craft::t('spare-change', 'In memory of'),
        };
    }

    /** @return array<string,string> */
    public static function options(): array
    {
        return [self::Honor->value => self::Honor->label(), self::Memory->value => self::Memory->label()];
    }
}
