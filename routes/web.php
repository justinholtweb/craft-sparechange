<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JustinHoltWeb\SpareChange\Http\Controllers\FrontController;
use JustinHoltWeb\SpareChange\Http\Controllers\FundraisersController;
use JustinHoltWeb\SpareChange\Http\Controllers\PortalController;
use JustinHoltWeb\SpareChange\Plugin;

// Site pages whose paths come from the settings (Settings → Plugins → Spare Change → General).
// Campaign pages aren't here: they're elements with URIs, routed through Campaign::route().

$settings = Plugin::getInstance()->getSettings();
$path = static fn (string $value): string => trim($value, '/');

if (($donation = $path($settings->donationPath)) !== '') {
    Route::get($donation.'/{reference}', [FrontController::class, 'donation'])
        ->where('reference', '[a-z0-9]{16}');
}

if (($portal = $path($settings->portalPath)) !== '') {
    Route::get($portal, [PortalController::class, 'index']);
    Route::get($portal.'/statement/{year}', [PortalController::class, 'statement'])->whereNumber('year');
}

if (($start = $path($settings->fundraiserStartPath)) !== '') {
    Route::get($start.'/{campaignSlug}', [FundraisersController::class, 'start'])->where('campaignSlug', '[^/]+');
}
