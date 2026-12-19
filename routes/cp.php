<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Controllers\Elements\ElementTypeIndexController;
use CraftCms\Cms\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Http\Controllers\CampaignsController;
use JustinHoltWeb\SpareChange\Http\Controllers\DonationsController;
use JustinHoltWeb\SpareChange\Http\Controllers\DonorsController;
use JustinHoltWeb\SpareChange\Http\Controllers\FormsController;
use JustinHoltWeb\SpareChange\Http\Controllers\FundsController;
use JustinHoltWeb\SpareChange\Http\Controllers\OverviewController;
use JustinHoltWeb\SpareChange\Http\Controllers\ReportsController;
use JustinHoltWeb\SpareChange\Http\Controllers\SettingsController;
use JustinHoltWeb\SpareChange\Http\Controllers\SubscriptionsController;
use JustinHoltWeb\SpareChange\Plugin;

use function CraftCms\Cms\cp_url;

// The CP group already applies `auth`, `can:accessCp` and the cpTrigger prefix. Craft only hides
// the nav item from users without access to the plugin, so every route checks it, and then the
// permission its Spare Change 5 action required. Writes are POST/DELETE with the CP's CSRF check.

$can = static fn (string $permission): string => 'can:'.$permission;

Route::middleware('can:accessPlugin-'.Plugin::HANDLE)->group(function () use ($can) {
    Route::get('spare-change', OverviewController::class)
        ->middleware($can(Plugin::PERMISSION_VIEW_DONATIONS))
        ->name('spare-change');

    // Donations ---------------------------------------------------------------------------------

    Route::middleware($can(Plugin::PERMISSION_VIEW_DONATIONS))->group(function () use ($can) {
        Route::get('spare-change/donations', ElementTypeIndexController::class)
            ->defaults('elementType', Donation::class)
            ->defaults('newElementRoute', 'spare-change.donations.new')
            ->name('spare-change.donations');
        Route::get('spare-change/donations/{donationId}', [DonationsController::class, 'show'])->whereNumber('donationId');

        Route::middleware($can(Plugin::PERMISSION_MANAGE_DONATIONS))->group(function () {
            Route::get('spare-change/donations/new', [DonationsController::class, 'create'])->name('spare-change.donations.new');
            Route::post('spare-change/donations', [DonationsController::class, 'store']);
            Route::post('spare-change/donations/{donationId}/mark-received', [DonationsController::class, 'markReceived'])->whereNumber('donationId');
            Route::post('spare-change/donations/{donationId}/resend-receipt', [DonationsController::class, 'resendReceipt'])->whereNumber('donationId');
            Route::post('spare-change/donations/{donationId}/clear-review', [DonationsController::class, 'clearReview'])->whereNumber('donationId');
            Route::post('spare-change/donations/{donationId}/reconcile', [DonationsController::class, 'reconcile'])->whereNumber('donationId');
        });

        Route::post('spare-change/donations/{donationId}/refund', [DonationsController::class, 'refund'])
            ->whereNumber('donationId')
            ->middleware($can(Plugin::PERMISSION_REFUND_DONATIONS));

        // Recurring gifts (Pro) ---------------------------------------------------------------------

        Route::get('spare-change/subscriptions', [SubscriptionsController::class, 'index'])->name('spare-change.subscriptions');
        Route::get('spare-change/subscriptions/{subscriptionId}', [SubscriptionsController::class, 'show'])->whereNumber('subscriptionId');
        Route::post('spare-change/subscriptions/{subscriptionId}/cancel', [SubscriptionsController::class, 'cancel'])
            ->whereNumber('subscriptionId')
            ->middleware($can(Plugin::PERMISSION_MANAGE_SUBSCRIPTIONS));
    });

    // Donors ------------------------------------------------------------------------------------

    Route::middleware($can(Plugin::PERMISSION_VIEW_DONORS))->group(function () use ($can) {
        Route::get('spare-change/donors', ElementTypeIndexController::class)
            ->defaults('elementType', Donor::class)
            ->name('spare-change.donors');
        Route::get('spare-change/donors/{donorId}', [DonorsController::class, 'show'])->whereNumber('donorId');
        Route::post('spare-change/donors/{donorId}', [DonorsController::class, 'save'])
            ->whereNumber('donorId')
            ->middleware($can(Plugin::PERMISSION_MANAGE_DONORS));
        Route::post('spare-change/donors/{donorId}/anonymize', [DonorsController::class, 'anonymize'])
            ->whereNumber('donorId')
            ->middleware($can(Plugin::PERMISSION_ANONYMIZE_DONORS));
    });

    // Campaigns: Craft's own index and editor. Anyone who can see donations can see campaigns. --

    Route::get('spare-change/campaigns', ElementTypeIndexController::class)
        ->defaults('elementType', Campaign::class)
        ->defaults('newElementRoute', 'spare-change.campaigns.new')
        ->name('spare-change.campaigns');
    Route::get('spare-change/campaigns/new', [CampaignsController::class, 'create'])
        ->middleware($can(Plugin::PERMISSION_MANAGE_CAMPAIGNS))
        ->name('spare-change.campaigns.new');
    // 5.x's edit URL, for bookmarks and old links.
    Route::get('spare-change/campaigns/{campaignId}', fn (int $campaignId) => redirect(cp_url("edit/$campaignId")))
        ->whereNumber('campaignId');

    // Reports (Pro) -----------------------------------------------------------------------------

    Route::middleware($can(Plugin::PERMISSION_VIEW_REPORTS))->group(function () {
        Route::get('spare-change/reports', [ReportsController::class, 'index'])->name('spare-change.reports');
        Route::get('spare-change/reports/gift-aid', [ReportsController::class, 'giftAid']);
    });

    // Settings: admins only. Forms, funds and the campaign layout are project config. ------------

    Route::middleware(RequireAdmin::class)->group(function () {
        Route::get('spare-change/settings', [SettingsController::class, 'index'])->name('spare-change.settings');
        Route::get('spare-change/settings/general', fn () => redirect(cp_url('settings/plugins/'.Plugin::HANDLE)));

        Route::get('spare-change/settings/forms', [FormsController::class, 'index']);
        Route::get('spare-change/settings/forms/new', [FormsController::class, 'create']);
        Route::post('spare-change/settings/forms', [FormsController::class, 'save']);
        Route::get('spare-change/settings/forms/{formUid}', [FormsController::class, 'edit'])->whereUuid('formUid');
        Route::delete('spare-change/settings/forms/{formUid}', [FormsController::class, 'destroy'])->whereUuid('formUid');

        Route::get('spare-change/settings/funds', [FundsController::class, 'index']);
        Route::get('spare-change/settings/funds/new', [FundsController::class, 'create']);
        Route::post('spare-change/settings/funds', [FundsController::class, 'save']);
        Route::get('spare-change/settings/funds/{fundUid}', [FundsController::class, 'edit'])->whereUuid('fundUid');
        Route::delete('spare-change/settings/funds/{fundUid}', [FundsController::class, 'destroy'])->whereUuid('fundUid');

        Route::get('spare-change/settings/campaign-fields', [SettingsController::class, 'campaignFields']);
        Route::post('spare-change/settings/campaign-fields', [SettingsController::class, 'saveCampaignFields']);

        Route::get('spare-change/settings/webhooks', [SettingsController::class, 'webhooks']);
        Route::post('spare-change/settings/webhooks/{webhookId}/retry', [SettingsController::class, 'retryWebhook'])->whereNumber('webhookId');
    });
});
