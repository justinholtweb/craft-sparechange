<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\controllers;

use Craft;
use craft\helpers\ElementHelper;
use craft\web\Controller;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * The campaigns index, and "New campaign" (a fresh draft opened in Craft's own element editor).
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class CampaignsController extends Controller
{
    public function actionIndex(): Response
    {
        if (!Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_MANAGE_CAMPAIGNS)) {
            $this->requirePermission(Plugin::PERMISSION_VIEW_DONATIONS);
        }

        return $this->renderTemplate('spare-change/campaigns/_index', [
            'canCreate' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_MANAGE_CAMPAIGNS),
        ]);
    }

    public function actionCreate(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE_CAMPAIGNS);
        $user = static::currentUser();
        $campaign = new Campaign();
        $campaign->enabled = true;
        $campaign->siteId = Craft::$app->getSites()->getPrimarySite()->id;

        if ($user === null || !Craft::$app->getElements()->canSave($campaign, $user)) {
            throw new ForbiddenHttpException('User not authorized to create campaigns.');
        }

        $campaign->title = $this->request->getParam('title');
        $campaign->slug = ElementHelper::tempSlug();
        $campaign->setScenario(Campaign::SCENARIO_ESSENTIALS);

        if (!Craft::$app->getDrafts()->saveElementAsDraft($campaign, $user->id, markAsSaved: false)) {
            throw new \RuntimeException('Couldn’t create a campaign: ' . implode(', ', $campaign->getFirstErrors()));
        }

        return $this->redirect($campaign->getCpEditUrl());
    }
}
