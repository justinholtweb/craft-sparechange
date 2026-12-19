<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use DateTime;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\BuildsScreens;
use JustinHoltWeb\SpareChange\Plugin;

use function CraftCms\Cms\t;

/** The section's front page: the last 30 days, live campaigns, and what needs a person. */
class OverviewController
{
    use BuildsScreens;

    public function __invoke(): CpScreenResponse
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();

        return $this->screen(t('Overview', category: 'spare-change'), 'overview')
            ->contentTemplate('spare-change/overview/_content', [
                'summary' => $plugin->reports->summary(new DateTime()->modify('-30 days'), new DateTime),
                'campaigns' => Campaign::find()->topLevel()->status(Campaign::STATUS_LIVE)->orderBy(Tables::CAMPAIGNS.'.raisedAmount', 'desc')->limit(6)->all(),
                'recent' => Donation::find()->testMode(false)->paid()->orderBy(Tables::DONATIONS.'.paidAt', 'desc')->limit(8)->all(),
                'review' => Donation::find()->needsReview()->limit(10)->all(),
                'pendingOffline' => Donation::find()->gateway('offline')->paymentStatus('pending')->count(),
                'currency' => $settings->getBaseCurrency(),
                'testMode' => $settings->isTestMode(),
                'isPro' => $plugin->isPro(),
                'gatewaysReady' => $plugin->gateways->getAvailableGateways() !== [],
            ]);
    }
}
