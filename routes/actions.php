<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JustinHoltWeb\SpareChange\Http\Controllers\DonateController;
use JustinHoltWeb\SpareChange\Http\Controllers\FrontController;
use JustinHoltWeb\SpareChange\Http\Controllers\FundraisersController;
use JustinHoltWeb\SpareChange\Http\Controllers\PortalController;
use JustinHoltWeb\SpareChange\Http\Controllers\WebhooksController;

// Public endpoints at `actions/spare-change/<path>`, the same URLs as Spare Change 5, so forms in
// overridden templates and the webhook endpoints registered with Stripe and PayPal keep working.
// Craft registers this file under the site action prefix (public) and the CP action prefix, so
// nothing control-panel-only belongs here: that's routes/cp.php.

Route::post('donate/start', [DonateController::class, 'start']);
Route::get('front/status', [FrontController::class, 'status']);

// CSRF-exempt (see Plugin::boot()): the gateway's signature authenticates the delivery.
Route::post('webhooks/receive', [WebhooksController::class, 'receive']);

Route::post('portal/request-link', [PortalController::class, 'requestLink']);
Route::post('portal/sign-out', [PortalController::class, 'signOut']);
Route::post('portal/cancel-subscription', [PortalController::class, 'cancelSubscription']);
Route::post('portal/save-details', [PortalController::class, 'saveDetails']);

Route::post('fundraisers/save', [FundraisersController::class, 'save']);
