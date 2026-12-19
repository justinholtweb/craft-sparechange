<?php

declare(strict_types=1);

use JustinHoltWeb\SpareChange\Models\Edition;
use JustinHoltWeb\SpareChange\Models\Settings;
use JustinHoltWeb\SpareChange\Plugin;

it('resolves an unset env reference to empty, a literal to itself', function () {
    expect(Settings::env('$SPARE_CHANGE_CHK_UNSET_'.time()))->toBe('')
        ->and(Settings::env('sk_live_chk'))->toBe('sk_live_chk');
});

it('normalises exchange rates from editable-table rows', function () {
    $s = new Settings;
    $s->setAttributes(['exchangeRates' => [['currency' => 'eur', 'rate' => '1.1'], ['currency' => 'bad', 'rate' => 'x']]]);

    expect($s->exchangeRates)->toBe(['EUR' => '1.1']);
});

it('knows the base rate and no rate for an unknown currency', function () {
    $settings = Plugin::getInstance()->getSettings();

    expect($settings->rateFor('USD'))->toBe('1')
        ->and($settings->rateFor('CHF'))->toBeNull();
});

it('refuses a URI format without {slug}', function () {
    expect((new Settings(['campaignUriFormat' => 'donate/campaign']))->validate())->toBeFalse();
});

it('refuses an invalid notify email', function () {
    expect((new Settings(['notifyEmails' => 'ok@example.test, nope']))->validate())->toBeFalse();
});

it('keeps the default when a number field is cleared, and takes null for a blank string', function () {
    $s = new Settings;
    $s->setAttributes(['rateLimit' => '', 'organizationName' => null, 'testMode' => null]);

    expect($s->rateLimit)->toBe(10)
        ->and($s->organizationName)->toBe('')
        ->and($s->testMode)->toBeFalse();
});

it('gives Lite none of the Pro features and Pro all of them', function () {
    expect(array_filter(Edition::features(false)))->toBe([])
        ->and(array_filter(Edition::features(true)))->toHaveCount(count(Edition::features(true)));
});

it('gates allows() on the edition', function () {
    $plugin = Plugin::getInstance();
    $plugin->edition = Plugin::EDITION_LITE;
    expect($plugin->allows('recurring'))->toBeFalse()->and($plugin->isPro())->toBeFalse();

    $plugin->edition = Plugin::EDITION_PRO;
    expect($plugin->allows('recurring'))->toBeTrue();
});

it('hands the exchange rates to the settings screen as rows, and reads rows back as a map', function () {
    $settings = new Settings(['exchangeRates' => ['EUR' => '1.10']]);

    expect($settings->validationData()['exchangeRates'])->toBe([['currency' => 'EUR', 'rate' => '1.10']])
        ->and((new Settings(['exchangeRates' => $settings->validationData()['exchangeRates']]))->exchangeRates)->toBe(['EUR' => '1.10']);
});
