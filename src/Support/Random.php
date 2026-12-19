<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Support;

/** Unguessable identifiers, from a CSPRNG. */
final class Random
{
    /** No 0/o, 1/l: references are read aloud and typed from receipts. */
    public const REFERENCE_CHARS = 'abcdefghijkmnpqrstuvwxyz23456789';

    /** A 16-character donation or subscription reference. */
    public static function reference(): string
    {
        return self::string(16, self::REFERENCE_CHARS);
    }

    public static function string(int $length, string $chars): string
    {
        $max = strlen($chars) - 1;
        $out = '';

        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, $max)];
        }

        return $out;
    }
}
