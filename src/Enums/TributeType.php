<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Enums;

use function CraftCms\Cms\t;

/**
 * A dedication on a gift (Pro).
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
enum TributeType: string
{
    case Honor = 'honor';
    case Memory = 'memory';

    public function label(): string
    {
        return match ($this) {
            self::Honor => t('In honor of', category: 'spare-change'),
            self::Memory => t('In memory of', category: 'spare-change'),
        };
    }

    /** @return array<string,string> */
    public static function options(): array
    {
        return [self::Honor->value => self::Honor->label(), self::Memory->value => self::Memory->label()];
    }
}
