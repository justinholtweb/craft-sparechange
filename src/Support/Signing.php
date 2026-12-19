<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Support;

/**
 * The keys Spare Change signs donor links with (receipts, statements, the portal).
 *
 * Craft 5 signed with its `securityKey`; Craft 6 has Laravel's `APP_KEY` instead. A receipt link
 * emailed before the upgrade must keep working, so verification also accepts Craft 5's key when
 * the site still has `CRAFT_SECURITY_KEY` in its environment, and Laravel's `previous_keys`.
 * New links are always signed with the current `APP_KEY`.
 */
final class Signing
{
    public static function sign(string $message, int $length = 32): string
    {
        return substr(hash_hmac('sha256', $message, self::currentKey()), 0, $length);
    }

    public static function verify(string $message, mixed $signature, int $length = 32): bool
    {
        if (! is_string($signature) || $signature === '') {
            return false;
        }

        foreach (self::keys() as $key) {
            if (hash_equals(substr(hash_hmac('sha256', $message, $key), 0, $length), $signature)) {
                return true;
            }
        }

        return false;
    }

    private static function currentKey(): string
    {
        return (string) config('app.key');
    }

    /** @return list<string> */
    private static function keys(): array
    {
        $previous = config('app.previous_keys', []);

        return array_values(array_unique(array_filter([
            self::currentKey(),
            ...(is_array($previous) ? $previous : []),
            (string) env('CRAFT_SECURITY_KEY', ''),
        ], static fn ($key) => is_string($key) && $key !== '')));
    }
}
