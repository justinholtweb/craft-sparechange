<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Ui\Controls\FieldLayoutDesigner;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Http\Request;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\BuildsScreens;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\RequiresAdminChanges;
use JustinHoltWeb\SpareChange\Models\Edition;
use JustinHoltWeb\SpareChange\Models\SettingsUi;
use JustinHoltWeb\SpareChange\Plugin;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * The Settings landing page, the campaign field layout and the webhook log. The plugin settings
 * themselves are on Craft's standard plugin settings screen ({@see SettingsUi}).
 */
class SettingsController
{
    use BuildsScreens;
    use RequiresAdminChanges;
    use RespondsWithFlash;

    public function index(): CpScreenResponse
    {
        $plugin = Plugin::getInstance();

        return $this->screen(t('Settings'), 'settings')
            ->contentTemplate('spare-change/settings/_index', [
                'isPro' => $plugin->isPro(),
                'features' => Edition::features($plugin->isPro()),
                'overridden' => array_values(array_filter(['campaign', '_form', 'donation', 'receipt', 'portal', 'statement', 'fundraiser'], Templates::isOverridden(...))),
                'testMode' => $plugin->getSettings()->isTestMode(),
            ]);
    }

    public function campaignFields(): CpScreenResponse
    {
        $layout = Fields::getLayoutByType(Campaign::class);
        $editable = $this->allowAdminChanges();

        return $this->screen(t('Campaign fields', category: 'spare-change'), 'settings', [t('Settings') => 'spare-change/settings'])
            ->ui(
                Ui::make([Field::make(null, FieldLayoutDesigner::make('fieldLayout')->elementType(Campaign::class))]),
                new UiContext(
                    values: ['fieldLayout' => ['id' => $layout?->id, 'uid' => $layout?->uid, ...($layout?->getConfig() ?? [])]],
                    mode: $editable ? ControlMode::Editable : ControlMode::ReadOnly,
                ),
                $editable ? ['submit' => ['method' => 'post', 'url' => cp_url('spare-change/settings/campaign-fields')]] : [],
            );
    }

    public function saveCampaignFields(): Response
    {
        $this->requireAdminChanges();
        $layout = Fields::assembleLayoutFromPost();
        $layout->type = Campaign::class;
        Plugin::getInstance()->campaigns->saveFieldLayout($layout);

        return $this->asSuccess(t('Campaign fields saved.', category: 'spare-change'), redirect: cp_url('spare-change/settings/campaign-fields'));
    }

    public function webhooks(Request $request): CpScreenResponse
    {
        $status = $request->query('status');
        $status = is_string($status) && $status !== '' ? $status : null;

        return $this->screen(t('Webhook log', category: 'spare-change'), 'settings', [t('Settings') => 'spare-change/settings'])
            ->contentTemplate('spare-change/settings/_webhooks', [
                'rows' => Plugin::getInstance()->webhooks->recent(100, $status),
                'status' => $status,
            ]);
    }

    /** Re-runs a failed delivery, from the webhook log. */
    public function retryWebhook(int $webhookId): Response
    {
        return Plugin::getInstance()->webhooks->retry($webhookId) > 0
            ? $this->asSuccess(t('Processed.', category: 'spare-change'))
            : $this->asFailure(t('It failed again; see the error on the row.', category: 'spare-change'));
    }
}
