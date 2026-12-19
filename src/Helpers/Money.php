<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Helpers;

use CraftCms\Cms\Support\Facades\I18N;
use InvalidArgumentException;
use NumberFormatter;

/**
 * Integer minor units ⇄ decimal strings, without floats.
 *
 * Every amount Spare Change stores is a `bigint` of the currency's smallest unit next to an
 * explicit ISO 4217 code. This class is the only place that knows how many decimal places a
 * currency has, and it never routes a value through a float: `"19.99"` becomes `1999` by string
 * arithmetic, because `(int)(19.99 * 100)` is `1998`.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Money
{
    // Constants
    // =========================================================================

    /**
     * Currencies whose exponent is not 2. Stripe's and PayPal's zero-decimal and three-decimal
     * lists agree on these.
     */
    public const EXPONENTS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0,
        'KRW' => 0, 'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0,
        'XOF' => 0, 'XPF' => 0, 'HUF' => 2, 'TWD' => 2,
        'BHD' => 3, 'JOD' => 3, 'KWD' => 3, 'OMR' => 3, 'TND' => 3,
    ];

    /** Currencies the settings screens offer. Any valid ISO code works; this is a shortlist. */
    public const COMMON = ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'NZD', 'CHF', 'SEK', 'NOK', 'DKK', 'JPY', 'MXN', 'BRL', 'INR', 'ZAR', 'SGD', 'HKD'];

    // Public Methods
    // =========================================================================

    /** Normalises and checks a currency code. */
    public static function currency(string $code): string
    {
        $code = strtoupper(trim($code));

        if (!preg_match('/^[A-Z]{3}$/', $code)) {
            throw new InvalidArgumentException("Not a currency code: $code");
        }

        return $code;
    }

    /** Whether a string is shaped like an ISO 4217 code. */
    public static function isCurrency(mixed $code): bool
    {
        return is_string($code) && (bool)preg_match('/^[A-Za-z]{3}$/', trim($code));
    }

    /** How many decimal places the currency's minor unit has. */
    public static function exponent(string $currency): int
    {
        return self::EXPONENTS[strtoupper($currency)] ?? 2;
    }

    /**
     * Parses a decimal amount into minor units, exactly.
     *
     * Accepts `"10"`, `"10.5"`, `"10.50"`, `"1,234.50"` (thousands separators are dropped) and ints.
     * Refuses more decimal places than the currency has rather than rounding them away — a donor
     * who typed `10.555` meant something, and it is not our place to decide what.
     *
     * @throws InvalidArgumentException
     */
    public static function toMinor(string|int $value, string $currency): int
    {
        if (is_int($value)) {
            return $value * (10 ** self::exponent($currency));
        }

        $value = str_replace([',', ' ', "\u{00A0}"], '', trim($value));
        $exponent = self::exponent($currency);

        if (!preg_match('/^(-?)(\d+)(?:\.(\d*))?$/', $value, $m)) {
            throw new InvalidArgumentException("Not an amount: $value");
        }

        $fraction = rtrim($m[3] ?? '', '0');

        if (strlen($fraction) > $exponent) {
            throw new InvalidArgumentException("Too many decimal places for $currency: $value");
        }

        $digits = ltrim($m[2] . str_pad($fraction, $exponent, '0'), '0');

        if ($digits === '') {
            return 0;
        }

        if (strlen($digits) > 15) {
            throw new InvalidArgumentException("Amount out of range: $value");
        }

        return ($m[1] === '-' ? -1 : 1) * (int)$digits;
    }

    /**
     * Minor units → a plain decimal string (`1999` USD → `"19.99"`), the shape PayPal's API and
     * Commerce's `donationAmount` want.
     */
    public static function toDecimal(int $minor, string $currency): string
    {
        $exponent = self::exponent($currency);
        $sign = $minor < 0 ? '-' : '';
        $digits = (string)abs($minor);

        if ($exponent === 0) {
            return $sign . $digits;
        }

        $digits = str_pad($digits, $exponent + 1, '0', STR_PAD_LEFT);

        return $sign . substr($digits, 0, -$exponent) . '.' . substr($digits, -$exponent);
    }

    /**
     * Minor units → a localised, symbol-bearing string for people (`$19.99`, `19,99 €`).
     *
     * Whole amounts drop their decimals when `$trimWhole` is set, which is what a giving level
     * button wants ("$25", not "$25.00").
     */
    public static function format(int $minor, string $currency, bool $trimWhole = false): string
    {
        $decimal = self::toDecimal($minor, $currency);
        $exponent = self::exponent($currency);
        $decimals = ($trimWhole && $minor % (10 ** $exponent) === 0) ? 0 : $exponent;

        try {
            $formatter = new NumberFormatter((string) I18N::getFormatter()->locale, NumberFormatter::CURRENCY);
            $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
            $formatted = $formatter->formatCurrency((float) $decimal, strtoupper($currency));

            if ($formatted === false) {
                throw new InvalidArgumentException($formatter->getErrorMessage());
            }

            return $formatted;
        } catch (\Throwable) {
            return strtoupper($currency) . ' ' . $decimal;
        }
    }

    /**
     * Converts an amount into another currency at a rate ("1 unit of `$from` = `$rate` units of
     * `$to`"), rounding half up to the target's minor unit.
     *
     * The one place a float is allowed: base-currency totals for goals and reports. The result is
     * an integer again before it is stored, and the rate is stored beside it.
     */
    public static function convert(int $minor, string $from, string $to, string $rate): int
    {
        if (strtoupper($from) === strtoupper($to)) {
            return $minor;
        }

        $shift = self::exponent($to) - self::exponent($from);

        return (int)round($minor * (float)$rate * (10 ** $shift), 0, PHP_ROUND_HALF_UP);
    }

    /**
     * The gross-up that leaves the charity with `$amount` after a percentage-plus-fixed fee.
     *
     * Percentages are basis points (290 = 2.9%) so the arithmetic stays in integers:
     * `total = ceil((amount + fixed) × 10000 / (10000 − bp))`. Returns the fee alone.
     */
    public static function grossUpFee(int $amount, int $basisPoints, int $fixed): int
    {
        if ($amount <= 0 || ($basisPoints <= 0 && $fixed <= 0)) {
            return 0;
        }

        $basisPoints = max(0, min(5000, $basisPoints));
        $numerator = ($amount + $fixed) * 10000;
        $denominator = 10000 - $basisPoints;
        $total = intdiv($numerator + $denominator - 1, $denominator);

        return max(0, $total - $amount);
    }
}
