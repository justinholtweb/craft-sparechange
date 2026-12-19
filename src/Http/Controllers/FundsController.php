<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Ui\Controls\Hidden;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\BuildsScreens;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\RequiresAdminChanges;
use JustinHoltWeb\SpareChange\Models\Fund;
use JustinHoltWeb\SpareChange\Plugin;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/** Funds and designations (Pro, project config). Admins only, where admin changes are allowed. */
class FundsController
{
    use BuildsScreens;
    use RequiresAdminChanges;
    use RespondsWithFlash;

    /**
     * Pro only. Checked per action, not in a constructor: the router keeps a controller instance,
     * so a constructor check would go stale in a long-running worker.
     */
    private function guard(): void
    {
        abort_unless(Plugin::getInstance()->allows('funds'), 404);
    }

    public function index(): CpScreenResponse
    {
        $this->guard();

        $editable = $this->allowAdminChanges();
        $rows = [];

        foreach (Plugin::getInstance()->funds->getAllFunds() as $fund) {
            $rows[] = [
                'id' => $fund->uid,
                'name' => ['label' => $fund->name, 'url' => cp_url("spare-change/settings/funds/{$fund->uid}")],
                'handle' => ['html' => '<code>'.e($fund->handle).'</code>'],
                'enabled' => $fund->enabled ? t('Yes') : t('No'),
                '_deletable' => $editable,
                '_deleteUrl' => cp_url("spare-change/settings/funds/{$fund->uid}"),
                '_deleteConfirmMessage' => t('Delete the “{name}” fund? Past donations keep it in their history.', ['name' => $fund->name], category: 'spare-change'),
            ];
        }

        $table = Table::make('sc-funds')
            ->columns([
                ['key' => 'name', 'label' => t('Name'), 'width' => '2fr'],
                ['key' => 'handle', 'label' => t('Handle')],
                ['key' => 'enabled', 'label' => t('Enabled')],
            ])
            ->rows($rows)
            ->emptyMessage(t('No funds exist yet. Without funds every gift is unrestricted.', category: 'spare-change'));

        if ($editable) {
            $table->createAction(t('New fund', category: 'spare-change'), cp_url('spare-change/settings/funds/new'))
                ->createActionInPageHeader()
                ->deletable();
        }

        return $this->screen(t('Funds', category: 'spare-change'), 'settings', [t('Settings') => 'spare-change/settings'])
            ->ui(Ui::make([$table]));
    }

    public function create(): CpScreenResponse
    {
        $this->guard();

        return $this->editor(new Fund);
    }

    public function edit(string $fundUid): CpScreenResponse
    {
        $this->guard();

        return $this->editor(Plugin::getInstance()->funds->getFundByUid($fundUid) ?? abort(404));
    }

    public function save(Request $request): Response
    {
        $this->guard();

        $this->requireAdminChanges();
        $funds = Plugin::getInstance()->funds;
        $uid = (string) $request->input('uid', '');
        $fund = $uid !== '' ? ($funds->getFundByUid($uid) ?? abort(404)) : new Fund;

        $fund->name = trim((string) $request->input('name'));
        $fund->handle = trim((string) $request->input('handle'));
        $fund->description = trim((string) $request->input('description', ''));
        $fund->enabled = $request->boolean('enabled', true);
        $fund->sortOrder = (int) $request->input('sortOrder', 0);

        if (! $funds->saveFund($fund)) {
            throw ValidationException::withMessages($fund->getErrors());
        }

        return $this->asSuccess(t('Fund saved.', category: 'spare-change'), redirect: cp_url('spare-change/settings/funds'));
    }

    public function destroy(string $fundUid): Response
    {
        $this->guard();

        $this->requireAdminChanges();
        $funds = Plugin::getInstance()->funds;
        $funds->deleteFund($funds->getFundByUid($fundUid) ?? abort(404));

        return $this->asSuccess(t('Fund deleted. Past donations keep it in their history.', category: 'spare-change'), redirect: cp_url('spare-change/settings/funds'));
    }

    private function editor(Fund $fund): CpScreenResponse
    {
        $editable = $this->allowAdminChanges();

        return $this->screen($fund->uid === null ? t('New fund', category: 'spare-change') : $fund->name, 'settings', [
            t('Settings') => 'spare-change/settings',
            t('Funds', category: 'spare-change') => 'spare-change/settings/funds',
        ])
            ->redirectUrl(cp_url('spare-change/settings/funds'))
            ->ui(
                Ui::make([
                    Field::make(null, Hidden::make('uid')),
                    Field::make(t('Name'), Text::make('name'))->required(),
                    Field::make(t('Handle'), Text::make('handle'))->required(),
                    Field::make(t('Description', category: 'spare-change'), Textarea::make('description')->rows(2))
                        ->instructions(t('Shown under the fund’s name on the form.', category: 'spare-change')),
                    Field::make(t('Enabled'), Lightswitch::make('enabled')),
                    Field::make(t('Order', category: 'spare-change'), Number::make('sortOrder')),
                ]),
                new UiContext(
                    values: ['uid' => $fund->uid, 'name' => $fund->name, 'handle' => $fund->handle, 'description' => $fund->description, 'enabled' => $fund->enabled, 'sortOrder' => $fund->sortOrder],
                    errors: $fund->getErrors(),
                    mode: $editable ? ControlMode::Editable : ControlMode::ReadOnly,
                ),
                $editable ? ['submit' => ['method' => 'post', 'url' => cp_url('spare-change/settings/funds')]] : [],
            );
    }
}
