<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\web\Controller;
use DateTime;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Plugin;
use yii\web\Response;

/**
 * The landing screen: the last 30 days, campaigns in progress, and anything needing a person.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class OverviewController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_DONATIONS);
        $plugin = Plugin::getInstance();
        $to = new DateTime();
        $from = (new DateTime())->modify('-30 days');

        return $this->renderTemplate('spare-change/overview/index', [
            'summary' => $plugin->reports->summary($from, $to),
            'campaigns' => Campaign::find()->topLevel()->status(Campaign::STATUS_LIVE)->orderBy(['sparechange_campaigns.raisedAmount' => SORT_DESC])->limit(6)->all(),
            'recent' => Donation::find()->testMode(false)->paid()->orderBy(['sparechange_donations.paidAt' => SORT_DESC])->limit(8)->all(),
            'review' => Donation::find()->needsReview()->limit(10)->all(),
            'pendingOffline' => (int)Donation::find()->gateway('offline')->paymentStatus('pending')->count(),
            'currency' => $plugin->getSettings()->getBaseCurrency(),
            'testMode' => $plugin->getSettings()->isTestMode(),
            'isPro' => $plugin->isPro(),
            'gatewaysReady' => $plugin->gateways->getAvailableGateways() !== [],
        ]);
    }
}
