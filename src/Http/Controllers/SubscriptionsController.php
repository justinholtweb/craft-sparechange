<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\web\Controller;
use JustinHoltWeb\SpareChange\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use function CraftCms\Cms\t;

/**
 * Recurring gifts (Pro): the list, one subscription with its payments, and cancelling.
 *
 * The screens stay readable on a downgraded Lite site — renewals keep arriving for subscriptions
 * made under Pro, and staff must be able to see and cancel them.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class SubscriptionsController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_DONATIONS);
        $plugin = Plugin::getInstance();
        $status = $this->request->getQueryParam('status');
        $where = [];

        if (is_string($status) && $status !== '') {
            $where['status'] = $status;
        }

        $page = max(1, (int)$this->request->getQueryParam('page', 1));

        return $this->renderTemplate('spare-change/subscriptions/_index', [
            'subscriptions' => $plugin->subscriptions->find($where, 50, ($page - 1) * 50),
            'total' => $plugin->subscriptions->count($where),
            'page' => $page,
            'status' => $status,
            'mrr' => $plugin->subscriptions->getMonthlyRecurring(),
            'currency' => $plugin->getSettings()->getBaseCurrency(),
        ]);
    }

    public function actionView(int $subscriptionId): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_DONATIONS);
        $subscription = Plugin::getInstance()->subscriptions->getById($subscriptionId) ?? throw new NotFoundHttpException();

        return $this->renderTemplate('spare-change/subscriptions/_view', [
            'subscription' => $subscription,
            'canCancel' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_MANAGE_SUBSCRIPTIONS) && $subscription->getIsLive(),
        ]);
    }

    public function actionCancel(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE_SUBSCRIPTIONS);
        $plugin = Plugin::getInstance();
        $subscription = $plugin->subscriptions->getById((int)$this->request->getRequiredBodyParam('subscriptionId')) ?? throw new NotFoundHttpException();

        try {
            $plugin->subscriptions->cancel($subscription);
        } catch (\Throwable $e) {
            return $this->asFailure(t('The gateway refused: {message}', ['message' => $e->getMessage()], category: 'spare-change'));
        }

        return $this->asSuccess(t('Recurring gift cancelled.', category: 'spare-change'));
    }
}
