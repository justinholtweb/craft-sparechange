<?php

declare(strict_types=1);

use JustinHoltWeb\SpareChange\Helpers\Money;

it('parses decimal strings to minor units without floats', function (string $value, string $currency, int $minor) {
    expect(Money::toMinor($value, $currency))->toBe($minor);
})->with([
    'USD with cents' => ['19.99', 'USD', 1999],
    'thousands separator' => ['1,234.5', 'USD', 123450],
    'JPY has no minor unit' => ['500', 'JPY', 500],
    'KWD has three decimals' => ['1.234', 'KWD', 1234],
]);

it('refuses too many decimals and garbage rather than rounding', function (string $value) {
    expect(fn () => Money::toMinor($value, 'USD'))->toThrow(InvalidArgumentException::class);
})->with(['10.555', 'ten']);

it('formats minor units back to decimals per currency', function () {
    expect(Money::toDecimal(5, 'USD'))->toBe('0.05')
        ->and(Money::toDecimal(1999, 'JPY'))->toBe('1999')
        ->and(Money::toDecimal(1234, 'KWD'))->toBe('1.234');
});

it('grosses up the fee so the charity keeps the whole gift', function () {
    expect(Money::grossUpFee(1000, 290, 30))->toBe(61);

    $fee = Money::grossUpFee(5000, 290, 30);
    $total = 5000 + $fee;
    $net = $total - (int) ceil($total * 0.029) - 30;

    expect($net)->toBeGreaterThanOrEqual(5000)->toBeLessThanOrEqual(5001);
});

it('converts between currencies to an integer', function () {
    expect(Money::convert(1000, 'EUR', 'USD', '1.10'))->toBe(1100);
});

it('formats with a currency symbol', function () {
    expect(Money::format(2500, 'USD'))->toContain('25')
        ->and(Money::format(123456, 'USD'))->toContain('1,234.56');
});
