<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\helpers\UrlHelper;
use craft\web\Controller;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Models\Edition;
use JustinHoltWeb\SpareChange\Plugin;
use yii\web\Response;

use function CraftCms\Cms\t;

/**
 * Settings screens. Admin-only; saving needs `allowAdminChanges` because settings are project
 * config.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class SettingsController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireAdmin(false);

        return parent::beforeAction($action);
    }

    public function actionGeneral(): Response
    {
        $plugin = Plugin::getInstance();

        return $this->screen('general', [
            'features' => Edition::features($plugin->isPro()),
            'currencies' => Money::COMMON,
            'overridden' => array_filter(['campaign', '_form', 'donation', 'receipt', 'portal', 'statement', 'fundraiser'], [Templates::class, 'isOverridden']),
        ]);
    }

    public function actionGateways(): Response
    {
        $plugin = Plugin::getInstance();
        $webhookUrls = [];

        foreach (['stripe', 'paypal'] as $handle) {
            $webhookUrls[$handle] = UrlHelper::actionUrl('spare-change/webhooks/receive', ['gateway' => $handle]);
        }

        return $this->screen('gateways', [
            'webhookUrls' => $webhookUrls,
            'gateways' => $plugin->gateways->getAllGateways(),
            'testMode' => $plugin->getSettings()->isTestMode(),
        ]);
    }

    public function actionReceipts(): Response
    {
        $settings = Plugin::getInstance()->getSettings();

        return $this->screen('receipts', [
            'example' => $settings->receiptPrefix . ($settings->receiptYearly ? date('Y') . '-' : '') . str_pad('1', max(1, $settings->receiptPadding), '0', STR_PAD_LEFT),
        ]);
    }

    public function actionWebhooks(): Response
    {
        $status = $this->request->getQueryParam('status');

        return $this->screen('webhooks', [
            'rows' => Plugin::getInstance()->webhooks->recent(100, is_string($status) && $status !== '' ? $status : null),
            'status' => $status,
        ]);
    }

    public function actionCampaignFields(): Response
    {
        return $this->screen('campaign-fields', [
            'fieldLayout' => Craft::$app->getFields()->getLayoutByType(Campaign::class),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $plugin = Plugin::getInstance();
        $posted = (array)$this->request->getBodyParam('settings', []);
        $settings = $plugin->getSettings();
        $settings->setAttributes($posted, false);

        if (!$settings->validate()) {
            Craft::$app->getUrlManager()->setRouteParams(['settings' => $settings]);

            return $this->asFailure(t('Couldn’t save the settings.', category: 'spare-change'));
        }

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $settings->toArray())) {
            return $this->asFailure(t('Couldn’t save the settings.', category: 'spare-change'));
        }

        return $this->asSuccess(t('Settings saved.', category: 'spare-change'));
    }

    public function actionSaveCampaignFields(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $layout = Craft::$app->getFields()->assembleLayoutFromPost();
        $layout->type = Campaign::class;
        Plugin::getInstance()->campaigns->saveFieldLayout($layout);

        return $this->asSuccess(t('Campaign fields saved.', category: 'spare-change'));
    }

    /** Re-runs a failed webhook delivery. Posted from the webhook log with sendActionRequest. */
    public function actionRetryWebhook(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $id = (int)$this->request->getRequiredBodyParam('id');
        $ok = Plugin::getInstance()->webhooks->retry($id);

        return $ok > 0
            ? $this->asSuccess(t('Processed.', category: 'spare-change'))
            : $this->asFailure(t('It failed again; see the error on the row.', category: 'spare-change'));
    }

    private function screen(string $template, array $variables): Response
    {
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('spare-change/settings/' . $template, $variables + [
            'settings' => Craft::$app->getUrlManager()->getRouteParams()['settings'] ?? $plugin->getSettings(),
            'isPro' => $plugin->isPro(),
            'selectedItem' => $template,
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }
}
