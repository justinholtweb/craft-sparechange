<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\web\Controller;
use JustinHoltWeb\SpareChange\Models\Fund;
use JustinHoltWeb\SpareChange\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use function CraftCms\Cms\t;

/**
 * Funds and designations (Pro, project config, admin-only).
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class FundsController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireAdmin();

        if (!Plugin::getInstance()->allows('funds')) {
            throw new NotFoundHttpException();
        }

        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('spare-change/settings/funds/_index', [
            'funds' => Plugin::getInstance()->funds->getAllFunds(),
        ]);
    }

    public function actionEdit(?string $fundUid = null, ?Fund $fund = null): Response
    {
        if ($fund === null) {
            $fund = $fundUid !== null
                ? (Plugin::getInstance()->funds->getFundByUid($fundUid) ?? throw new NotFoundHttpException())
                : new Fund();
        }

        return $this->renderTemplate('spare-change/settings/funds/_edit', ['fund' => $fund]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $funds = Plugin::getInstance()->funds;
        $uid = $this->request->getBodyParam('uid');
        $fund = $uid ? ($funds->getFundByUid((string)$uid) ?? throw new NotFoundHttpException()) : new Fund();

        $fund->name = trim((string)$this->request->getBodyParam('name'));
        $fund->handle = trim((string)$this->request->getBodyParam('handle'));
        $fund->description = trim((string)$this->request->getBodyParam('description', ''));
        $fund->enabled = (bool)$this->request->getBodyParam('enabled', true);
        $fund->sortOrder = (int)$this->request->getBodyParam('sortOrder', 0);

        if (!$funds->saveFund($fund)) {
            Craft::$app->getUrlManager()->setRouteParams(['fund' => $fund]);

            return $this->asFailure(t('Couldn’t save the fund.', category: 'spare-change'));
        }

        return $this->asSuccess(t('Fund saved.', category: 'spare-change'), [], 'spare-change/settings/funds');
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $funds = Plugin::getInstance()->funds;
        $fund = $funds->getFundByUid((string)$this->request->getRequiredBodyParam('uid')) ?? throw new NotFoundHttpException();
        $funds->deleteFund($fund);

        return $this->asSuccess(t('Fund deleted. Past donations keep it in their history.', category: 'spare-change'), [], 'spare-change/settings/funds');
    }
}
