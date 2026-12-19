<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Hidden;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Table as TableControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JustinHoltWeb\SpareChange\Enums\Frequency;
use JustinHoltWeb\SpareChange\Enums\PaymentMode;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\BuildsScreens;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\RequiresAdminChanges;
use JustinHoltWeb\SpareChange\Models\DonationForm;
use JustinHoltWeb\SpareChange\Plugin;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * Donation forms (project config): what a donor may choose. Admins only, where admin changes are
 * allowed. Amounts are entered as decimals and stored as minor units.
 */
class FormsController
{
    use BuildsScreens;
    use RequiresAdminChanges;
    use RespondsWithFlash;

    public function index(): CpScreenResponse
    {
        $editable = $this->allowAdminChanges();
        $rows = [];

        foreach (Plugin::getInstance()->forms->getAllForms() as $form) {
            $rows[] = [
                'id' => $form->uid,
                'name' => ['label' => $form->name, 'url' => cp_url("spare-change/settings/forms/{$form->uid}")],
                'handle' => ['html' => '<code>'.e($form->handle).'</code>'],
                'currency' => $form->currency,
                '_deletable' => $editable,
                '_deleteUrl' => cp_url("spare-change/settings/forms/{$form->uid}"),
                '_deleteConfirmMessage' => t('Delete the “{name}” form? Campaigns using it fall back to the first form.', ['name' => $form->name], category: 'spare-change'),
            ];
        }

        $table = Table::make('sc-forms')
            ->columns([
                ['key' => 'name', 'label' => t('Name'), 'width' => '2fr'],
                ['key' => 'handle', 'label' => t('Handle')],
                ['key' => 'currency', 'label' => t('Currency', category: 'spare-change')],
            ])
            ->rows($rows)
            ->emptyMessage(t('No donation forms exist yet.', category: 'spare-change'));

        if ($editable) {
            $table->createAction(t('New form', category: 'spare-change'), cp_url('spare-change/settings/forms/new'))
                ->createActionInPageHeader()
                ->deletable();
        }

        return $this->screen(t('Donation forms', category: 'spare-change'), 'settings', [t('Settings') => 'spare-change/settings'])
            ->ui(Ui::make([$table]));
    }

    public function create(): CpScreenResponse
    {
        $currency = Plugin::getInstance()->getSettings()->getBaseCurrency();

        return $this->editor(new DonationForm([
            'currency' => $currency,
            'levels' => [['amount' => Money::toMinor('25', $currency)], ['amount' => Money::toMinor('50', $currency)], ['amount' => Money::toMinor('100', $currency)]],
        ]));
    }

    public function edit(string $formUid): CpScreenResponse
    {
        return $this->editor(Plugin::getInstance()->forms->getFormByUid($formUid) ?? abort(404));
    }

    public function save(Request $request): Response
    {
        $this->requireAdminChanges();
        $forms = Plugin::getInstance()->forms;
        $uid = (string) $request->input('uid', '');
        $form = $uid !== '' ? ($forms->getFormByUid($uid) ?? abort(404)) : new DonationForm;
        $currency = Money::isCurrency($request->input('currency')) ? strtoupper((string) $request->input('currency')) : $form->currency;
        $errors = [];

        $minor = static function (mixed $value, string $field) use ($currency, &$errors): int {
            $value = trim((string) $value);

            if ($value === '') {
                return 0;
            }

            try {
                return Money::toMinor($value, $currency);
            } catch (InvalidArgumentException) {
                $errors[$field][] = t('“{value}” isn’t an amount.', ['value' => $value], category: 'spare-change');

                return 0;
            }
        };

        $levels = [];

        foreach ((array) $request->input('levels', []) as $row) {
            if (! is_array($row) || trim((string) ($row['amount'] ?? '')) === '') {
                continue;
            }

            if (($amount = $minor($row['amount'], 'levels')) > 0) {
                $levels[] = ['amount' => $amount, 'label' => trim((string) ($row['label'] ?? ''))];
            }
        }

        $list = static fn (mixed $value): array => array_values(array_filter(array_map('strval', (array) $value), static fn (string $v) => $v !== ''));

        $form->setAttributes([
            'name' => trim((string) $request->input('name')),
            'handle' => trim((string) $request->input('handle')),
            'currency' => $currency,
            'currencies' => array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $request->input('currencies', '')) ?: []))),
            'levels' => $levels,
            'defaultAmount' => $minor($request->input('defaultAmount'), 'defaultAmount'),
            'allowCustomAmount' => $request->boolean('allowCustomAmount'),
            'minAmount' => $minor($request->input('minAmount'), 'minAmount') ?: 100,
            'maxAmount' => $minor($request->input('maxAmount'), 'maxAmount'),
            'frequencies' => $list($request->input('frequencies', ['once'])) ?: ['once'],
            'defaultFrequency' => (string) $request->input('defaultFrequency', 'once'),
            'feeRecovery' => (string) $request->input('feeRecovery', DonationForm::FEES_OFF),
            'feeRecoveryDefault' => $request->boolean('feeRecoveryDefault'),
            'tributes' => $request->boolean('tributes'),
            'funds' => $list($request->input('funds', [])),
            'defaultFund' => (string) $request->input('defaultFund', ''),
            'gateways' => $list($request->input('gateways', [])),
            'askAddress' => $request->boolean('askAddress'),
            'askPhone' => $request->boolean('askPhone'),
            'allowAnonymous' => $request->boolean('allowAnonymous'),
            'allowComment' => $request->boolean('allowComment'),
            'giftAid' => $request->boolean('giftAid'),
            'heading' => (string) $request->input('heading', ''),
            'intro' => (string) $request->input('intro', ''),
            'submitLabel' => (string) $request->input('submitLabel', ''),
        ]);

        // A form from 5.x's Commerce mode keeps its mode until Commerce 6 is out; nothing else may pick it.
        if ($form->paymentMode !== PaymentMode::Commerce->value) {
            $form->paymentMode = PaymentMode::Standalone->value;
        }

        if ($errors !== [] || ! $forms->saveForm($form)) {
            // Inertia keeps the form as it was and shows these against their fields.
            throw ValidationException::withMessages(array_merge_recursive($form->getErrors(), $errors));
        }

        return $this->asSuccess(t('Form saved.', category: 'spare-change'), redirect: cp_url('spare-change/settings/forms'));
    }

    public function destroy(string $formUid): Response
    {
        $this->requireAdminChanges();
        $forms = Plugin::getInstance()->forms;
        $forms->deleteForm($forms->getFormByUid($formUid) ?? abort(404));

        return $this->asSuccess(t('Form deleted.', category: 'spare-change'), redirect: cp_url('spare-change/settings/forms'));
    }

    private function editor(DonationForm $form): CpScreenResponse
    {
        $plugin = Plugin::getInstance();
        $isPro = $plugin->isPro();
        $editable = $this->allowAdminChanges();
        $decimal = static fn (int $minor) => $minor > 0 ? Money::toDecimal($minor, $form->currency) : '';
        $title = $form->uid === null ? t('New donation form', category: 'spare-change') : $form->name;

        $frequencies = array_map(static fn (Frequency $f) => ['label' => $f->label(), 'value' => $f->value], Frequency::cases());
        $funds = array_map(static fn ($fund) => ['label' => $fund->name, 'value' => (string) $fund->uid], $plugin->funds->getAllFunds());
        $gateways = [];

        foreach ($plugin->gateways->getAllGateways() as $handle => $gateway) {
            $gateways[] = ['label' => $gateway->getName(), 'value' => $handle];
        }

        $nodes = [
            ...($editable ? [] : [Callout::make('sc-readonly', t('Donation forms can only be changed where admin changes are allowed.', category: 'spare-change'))->variant('warning')]),
            ...($form->getPaymentMode() === PaymentMode::Commerce ? [Callout::make('sc-commerce', t('This form took donations through Commerce. Commerce mode returns once Craft Commerce 6 is released; until then the form shows a notice instead of taking gifts.', category: 'spare-change'))->variant('warning')] : []),
            Field::make(null, Hidden::make('uid')),
            Field::make(t('Name'), Text::make('name'))->required(),
            Field::make(t('Handle'), Text::make('handle'))->required()
                ->instructions(t('How templates refer to this form: `craft.spareChange.donationForm(\'handle\')`.', category: 'spare-change')),
            Field::make(t('Currency', category: 'spare-change'), Text::make('currency')->maxLength(3)->size(5)),

            Heading::make('sc-amounts', t('Amounts', category: 'spare-change')),
            Field::make(t('Suggested amounts', category: 'spare-change'), TableControl::make('levels')->columns([
                'amount' => ['heading' => t('Amount', category: 'spare-change'), 'type' => 'singleline'],
                'label' => ['heading' => t('Label (optional)', category: 'spare-change'), 'type' => 'singleline'],
            ])->addRowLabel(t('Add an amount', category: 'spare-change'))),
            Field::make(t('Preselected amount', category: 'spare-change'), Text::make('defaultAmount')->inputMode('decimal'))
                ->instructions(t('One of the suggested amounts, or blank for none.', category: 'spare-change')),
            Field::make(t('Allow a custom amount', category: 'spare-change'), Lightswitch::make('allowCustomAmount')),
            Field::make(t('Minimum', category: 'spare-change'), Text::make('minAmount')->inputMode('decimal')),
            Field::make(t('Maximum', category: 'spare-change'), Text::make('maxAmount')->inputMode('decimal'))
                ->instructions(t('Blank for no maximum.', category: 'spare-change')),

            Heading::make('sc-options', t('Options', category: 'spare-change')),
            Field::make(t('Frequencies', category: 'spare-change'), Choice::make('frequencies')->options($frequencies)->multiple()->presentation(ChoicePresentation::Checkboxes))
                ->instructions($isPro || ! Plugin::$offerPro ? null : t('Recurring frequencies need Spare Change Pro; Lite offers one-time gifts.', category: 'spare-change')),
            Field::make(t('Default frequency', category: 'spare-change'), Choice::make('defaultFrequency')->options($frequencies)),
            Field::make(t('Payment methods', category: 'spare-change'), Choice::make('gateways')->options($gateways)->multiple()->presentation(ChoicePresentation::Checkboxes))
                ->instructions(t('None ticked means every enabled one.', category: 'spare-change')),
            Field::make(t('Ask for an address', category: 'spare-change'), Lightswitch::make('askAddress')),
            Field::make(t('Ask for a phone number', category: 'spare-change'), Lightswitch::make('askPhone')),
            Field::make(t('Let donors give anonymously', category: 'spare-change'), Lightswitch::make('allowAnonymous')),
            Field::make(t('Let donors leave a comment', category: 'spare-change'), Lightswitch::make('allowComment')),
        ];

        if ($isPro) {
            array_push($nodes,
                Heading::make('sc-pro', t('Pro', category: 'spare-change')),
                Field::make(t('Other currencies', category: 'spare-change'), Text::make('currencies'))
                    ->instructions(t('Comma-separated codes, each with an exchange rate in the settings.', category: 'spare-change')),
                Field::make(t('Fee recovery', category: 'spare-change'), Choice::make('feeRecovery')->options([
                    ['label' => t('Off', category: 'spare-change'), 'value' => DonationForm::FEES_OFF],
                    ['label' => t('Donor chooses', category: 'spare-change'), 'value' => DonationForm::FEES_OPTIONAL],
                    ['label' => t('Always', category: 'spare-change'), 'value' => DonationForm::FEES_ALWAYS],
                ])),
                Field::make(t('Fee recovery ticked by default', category: 'spare-change'), Lightswitch::make('feeRecoveryDefault')),
                Field::make(t('Tributes (in honor / in memory)', category: 'spare-change'), Lightswitch::make('tributes')),
                Field::make(t('Funds the donor can choose', category: 'spare-change'), Choice::make('funds')->options($funds)->multiple()->presentation(ChoicePresentation::Checkboxes)),
                Field::make(t('Default fund', category: 'spare-change'), Choice::make('defaultFund')->options([['label' => t('Unrestricted', category: 'spare-change'), 'value' => ''], ...$funds])),
                Field::make(t('Offer Gift Aid', category: 'spare-change'), Lightswitch::make('giftAid')),
            );
        }

        array_push($nodes,
            Heading::make('sc-copy', t('Wording', category: 'spare-change')),
            Field::make(t('Heading', category: 'spare-change'), Text::make('heading')),
            Field::make(t('Introduction', category: 'spare-change'), Textarea::make('intro')->rows(3)),
            Field::make(t('Button label', category: 'spare-change'), Text::make('submitLabel')->placeholder(t('Donate', category: 'spare-change'))),
        );

        $values = [
            'uid' => $form->uid,
            'name' => $form->name,
            'handle' => $form->handle,
            'currency' => $form->currency,
            'currencies' => implode(', ', $form->currencies),
            'levels' => array_map(static fn (array $l) => ['amount' => Money::toDecimal((int) ($l['amount'] ?? 0), $form->currency), 'label' => (string) ($l['label'] ?? '')], $form->levels),
            'defaultAmount' => $decimal($form->defaultAmount),
            'allowCustomAmount' => $form->allowCustomAmount,
            'minAmount' => $decimal($form->minAmount),
            'maxAmount' => $decimal($form->maxAmount),
            'frequencies' => $form->frequencies,
            'defaultFrequency' => $form->defaultFrequency,
            'gateways' => $form->gateways,
            'askAddress' => $form->askAddress,
            'askPhone' => $form->askPhone,
            'allowAnonymous' => $form->allowAnonymous,
            'allowComment' => $form->allowComment,
            'feeRecovery' => $form->feeRecovery,
            'feeRecoveryDefault' => $form->feeRecoveryDefault,
            'tributes' => $form->tributes,
            'funds' => $form->funds,
            'defaultFund' => $form->defaultFund,
            'giftAid' => $form->giftAid,
            'heading' => $form->heading,
            'intro' => $form->intro,
            'submitLabel' => $form->submitLabel,
        ];

        return $this->screen($title, 'settings', [
            t('Settings') => 'spare-change/settings',
            t('Donation forms', category: 'spare-change') => 'spare-change/settings/forms',
        ])
            ->redirectUrl(cp_url('spare-change/settings/forms'))
            ->ui(
                Ui::make($nodes),
                new UiContext(values: $values, errors: $form->getErrors(), mode: $editable ? ControlMode::Editable : ControlMode::ReadOnly),
                $editable ? ['submit' => ['method' => 'post', 'url' => cp_url('spare-change/settings/forms')]] : [],
            );
    }
}
