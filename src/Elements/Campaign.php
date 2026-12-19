<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements;

use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Route\ElementRoute;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\DateTime as DateTimeControl;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Slug;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Queries\CampaignQuery;
use JustinHoltWeb\SpareChange\Elements\Validation\CampaignRules;
use JustinHoltWeb\SpareChange\Enums\GoalType;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Http\Controllers\FrontController;
use JustinHoltWeb\SpareChange\Models\DonationForm;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Services\Campaigns;
use Override;
use Stringable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * A fundraising campaign, or (Pro) a supporter's fundraiser page under one.
 *
 * Totals (`raisedAmount`, `donationCount`, `donorCount`) are recomputed from the ledger by
 * {@see Campaigns::recalculate()}, never incremented, and the
 * element save never writes them. A fundraiser page's gifts also count towards its parent.
 */
#[Ruleset(CampaignRules::class)] // @phpstan-ignore argument.type
class Campaign extends Element
{
    public const STATUS_LIVE = 'live';

    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_ENDED = 'ended';

    public const STATUS_PENDING_APPROVAL = 'pendingApproval';

    /** What the element editor may set. Totals, the parent and the owner never come from a post. */
    public const EDITABLE = [
        'title', 'slug', 'enabled', 'formUid', 'goalType', 'goalAmountDecimal', 'goalCount',
        'startDate', 'endDate', 'acceptDonations', 'allowFundraisers', 'approveFundraisers', 'story',
    ];

    public ?int $parentId = null;

    public ?int $ownerId = null;

    public ?string $formUid = null;

    public string $goalType = 'amount';

    public int $goalAmount = 0;

    public int $goalCount = 0;

    public ?DateTime $startDate = null;

    public ?DateTime $endDate = null;

    public bool $acceptDonations = true;

    public bool $allowFundraisers = false;

    public bool $approveFundraisers = true;

    public ?string $story = null;

    public int $raisedAmount = 0;

    public int $donationCount = 0;

    public int $donorCount = 0;

    /** Set when a posted goal amount couldn't be read; the rules report it. */
    public bool $goalAmountInvalid = false;

    #[Override]
    public static function displayName(): string
    {
        return t('Campaign', category: 'spare-change');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('campaign', category: 'spare-change');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Campaigns', category: 'spare-change');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('campaigns', category: 'spare-change');
    }

    #[Override]
    public static function refHandle(): ?string
    {
        return 'campaign';
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public static function hasUris(): bool
    {
        return true;
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return false;
    }

    #[Override]
    public static function hasStatuses(): bool
    {
        return true;
    }

    #[Override]
    public static function hasDrafts(): bool
    {
        return true;
    }

    /** @return array<string, array{label: string, color: string}> */
    #[Override]
    public static function statuses(): array
    {
        return [
            self::STATUS_LIVE => ['label' => t('Live', category: 'spare-change'), 'color' => 'green'],
            self::STATUS_UPCOMING => ['label' => t('Upcoming', category: 'spare-change'), 'color' => 'orange'],
            self::STATUS_ENDED => ['label' => t('Ended', category: 'spare-change'), 'color' => 'gray'],
            self::STATUS_PENDING_APPROVAL => ['label' => t('Awaiting approval', category: 'spare-change'), 'color' => 'blue'],
            self::STATUS_DISABLED => ['label' => t('Disabled'), 'color' => 'gray'],
        ];
    }

    #[Override]
    public static function find(): CampaignQuery
    {
        return new CampaignQuery;
    }

    /** @return array<int, mixed> */
    #[Override]
    protected static function defineSources(string $context): array
    {
        $sources = [
            [
                'key' => '*',
                'label' => t('All campaigns', category: 'spare-change'),
                'criteria' => ['topLevel' => true],
                'defaultSort' => ['dateCreated', 'desc'],
            ],
        ];

        if (Plugin::getInstance()->isPro()) {
            $sources[] = [
                'key' => 'fundraisers',
                'label' => t('Fundraiser pages', category: 'spare-change'),
                'criteria' => ['topLevel' => false],
                'defaultSort' => ['dateCreated', 'desc'],
            ];
        }

        return $sources;
    }

    /** @return array<string, array{label: string}> */
    #[Override]
    protected static function defineTableAttributes(): array
    {
        return [
            'raised' => ['label' => t('Raised', category: 'spare-change')],
            'progress' => ['label' => t('Progress', category: 'spare-change')],
            'donationCount' => ['label' => t('Donations', category: 'spare-change')],
            'donorCount' => ['label' => t('Donors', category: 'spare-change')],
            'startDate' => ['label' => t('Starts', category: 'spare-change')],
            'endDate' => ['label' => t('Ends', category: 'spare-change')],
            'parent' => ['label' => t('Parent campaign', category: 'spare-change')],
            'owner' => ['label' => t('Fundraiser', category: 'spare-change')],
            'uri' => ['label' => t('URI')],
            'dateCreated' => ['label' => t('Date Created')],
        ];
    }

    /** @return string[] */
    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        return $source === 'fundraisers'
            ? ['parent', 'owner', 'raised', 'progress', 'donationCount']
            : ['raised', 'progress', 'donationCount', 'donorCount', 'endDate'];
    }

    /** @return array<int|string, mixed> */
    #[Override]
    protected static function defineSortOptions(): array
    {
        $t = Tables::CAMPAIGNS;

        return [
            'title' => t('Title'),
            ['label' => t('Raised', category: 'spare-change'), 'orderBy' => "$t.raisedAmount", 'attribute' => 'raised', 'defaultDir' => 'desc'],
            ['label' => t('Donations', category: 'spare-change'), 'orderBy' => "$t.donationCount", 'attribute' => 'donationCount', 'defaultDir' => 'desc'],
            ['label' => t('Ends', category: 'spare-change'), 'orderBy' => "$t.endDate", 'attribute' => 'endDate'],
            'dateCreated' => t('Date Created'),
        ];
    }

    /** @return string[] */
    #[Override]
    protected static function defineSearchableAttributes(): array
    {
        return ['story'];
    }

    /**
     * Live / upcoming / ended come from the dates; a disabled fundraiser page is waiting for
     * approval.
     */
    #[Override]
    public function getStatus(): ?string
    {
        $status = parent::getStatus();

        if ($status !== self::STATUS_ENABLED) {
            return $this->parentId !== null && $status === self::STATUS_DISABLED && ! $this->getIsApproved()
                ? self::STATUS_PENDING_APPROVAL
                : $status;
        }

        $now = new DateTime;

        if ($this->startDate !== null && $this->startDate > $now) {
            return self::STATUS_UPCOMING;
        }

        if ($this->endDate !== null && $this->endDate <= $now) {
            return self::STATUS_ENDED;
        }

        return self::STATUS_LIVE;
    }

    public function getIsApproved(): bool
    {
        return $this->enabled;
    }

    /** Whether the form may take a gift for this campaign right now (and for its parent). */
    public function getIsAcceptingDonations(): bool
    {
        if (! $this->acceptDonations || $this->getStatus() !== self::STATUS_LIVE) {
            return false;
        }

        $parent = $this->getParent();

        return $parent === null || $parent->getIsAcceptingDonations();
    }

    public function getGoalType(): GoalType
    {
        return GoalType::tryFrom($this->goalType) ?? GoalType::None;
    }

    public function getGoal(): int
    {
        return match ($this->getGoalType()) {
            GoalType::Amount => $this->goalAmount,
            GoalType::Donations, GoalType::Donors => $this->goalCount,
            GoalType::None => 0,
        };
    }

    public function getProgressValue(): int
    {
        return match ($this->getGoalType()) {
            GoalType::Amount, GoalType::None => $this->raisedAmount,
            GoalType::Donations => $this->donationCount,
            GoalType::Donors => $this->donorCount,
        };
    }

    public function getPercent(bool $capped = true): int
    {
        $goal = $this->getGoal();

        if ($goal <= 0) {
            return 0;
        }

        $percent = (int) floor($this->getProgressValue() * 100 / $goal);

        return $capped ? max(0, min(100, $percent)) : max(0, $percent);
    }

    /** Goals and totals are kept in the base currency. */
    public function getCurrency(): string
    {
        return Plugin::getInstance()->getSettings()->getBaseCurrency();
    }

    public function getRaised(): string
    {
        return Money::format($this->raisedAmount, $this->getCurrency(), true);
    }

    public function getGoalLabel(): string
    {
        return match ($this->getGoalType()) {
            GoalType::Amount => Money::format($this->goalAmount, $this->getCurrency(), true),
            GoalType::Donations => t('{n, plural, =1{# donation} other{# donations}}', ['n' => $this->goalCount], category: 'spare-change'),
            GoalType::Donors => t('{n, plural, =1{# donor} other{# donors}}', ['n' => $this->goalCount], category: 'spare-change'),
            GoalType::None => '',
        };
    }

    /** The goal as a decimal string for the editor. Money never passes through a float. */
    public function getGoalAmountDecimal(): string
    {
        return $this->goalAmount > 0 ? Money::toDecimal($this->goalAmount, $this->getCurrency()) : '';
    }

    public function setGoalAmountDecimal(mixed $value): void
    {
        $value = trim((string) $value);

        try {
            $this->goalAmount = $value === '' ? 0 : max(0, Money::toMinor($value, $this->getCurrency()));
            $this->goalAmountInvalid = false;
        } catch (InvalidArgumentException) {
            $this->goalAmountInvalid = true;
        }
    }

    /** The campaign a fundraiser page belongs to. Not a structure: pages are one level deep. */
    #[Override]
    public function getParent(): ?self
    {
        if ($this->parentId === null) {
            return null;
        }

        return self::find()->id($this->parentId)->status(null)->one();
    }

    public function getOwner(): ?User
    {
        return $this->ownerId !== null ? Users::getUserById($this->ownerId) : null;
    }

    public function getIsFundraiser(): bool
    {
        return $this->parentId !== null;
    }

    /** The campaign's form, else its parent's, else the first form. */
    public function getForm(): ?DonationForm
    {
        $forms = Plugin::getInstance()->forms;

        if ($this->formUid !== null && ($form = $forms->getFormByUid($this->formUid)) !== null) {
            return $form;
        }

        if (($parent = $this->getParent()) !== null) {
            return $parent->getForm();
        }

        return $forms->getAllForms()[0] ?? null;
    }

    /**
     * The fundraiser pages under this campaign, highest raised first.
     *
     * @return self[]
     */
    public function getFundraisers(int $limit = 10): array
    {
        return self::find()
            ->parentId($this->id)
            ->orderBy(Tables::CAMPAIGNS.'.raisedAmount', 'desc')
            ->limit($limit)
            ->all();
    }

    /** A fundraiser's story is plain text: paragraphs and line breaks, every character escaped. */
    public function getStoryHtml(): HtmlString
    {
        $paragraphs = preg_split('/\R{2,}/', trim((string) $this->story)) ?: [];
        $html = '';

        foreach ($paragraphs as $paragraph) {
            if (trim($paragraph) !== '') {
                $html .= '<p>'.nl2br(e(trim($paragraph)))."</p>\n";
            }
        }

        return new HtmlString($html);
    }

    #[Override]
    public function getUriFormat(): ?string
    {
        $settings = Plugin::getInstance()->getSettings();
        $format = trim($this->parentId !== null ? $settings->fundraiserUriFormat : $settings->campaignUriFormat, '/');

        return $format !== '' ? $format : null;
    }

    #[Override]
    public function getFieldLayout(): ?FieldLayout
    {
        return Fields::getLayoutByType(self::class);
    }

    #[Override]
    public function getPostEditUrl(): ?string
    {
        return cp_url('spare-change/campaigns');
    }

    /*
     * Permission checks only. Craft 6's parent methods ask the Gate, whose element policy calls
     * these overrides again, so calling `parent::` here would recurse until memory runs out.
     */

    #[Override]
    public function canView(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE_CAMPAIGNS) || $user->can(Plugin::PERMISSION_VIEW_DONATIONS);
    }

    #[Override]
    public function canSave(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE_CAMPAIGNS);
    }

    #[Override]
    public function canDuplicate(User $user): bool
    {
        return $this->canSave($user);
    }

    #[Override]
    public function canDelete(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_DELETE_CAMPAIGNS);
    }

    #[Override]
    public function canCreateDrafts(User $user): bool
    {
        return $this->canSave($user);
    }

    /**
     * The core editor passes every posted attribute through here, so a crafted post could set
     * the totals, the parent or the owner. Only {@see self::EDITABLE} gets through.
     *
     * @param  array<string, mixed>  $values
     */
    #[Override]
    public function setAttributesFromRequest(array $values): void
    {
        $values = array_intersect_key($values, array_flip(self::EDITABLE));

        foreach (['startDate', 'endDate'] as $date) {
            if (array_key_exists($date, $values) && ! $values[$date] instanceof DateTime) {
                $values[$date] = DateTimeHelper::toDateTime($values[$date]) ?: null;
            }
        }

        if (array_key_exists('formUid', $values) && ($values['formUid'] === '' || $values['formUid'] === null)) {
            $values['formUid'] = null;
        }

        if (array_key_exists('goalCount', $values)) {
            $values['goalCount'] = is_numeric($values['goalCount']) ? (int) $values['goalCount'] : 0;
        }

        // A fundraiser page's own story is its story; the fundraising switches are the campaign's.
        if ($this->parentId !== null) {
            unset($values['allowFundraisers'], $values['approveFundraisers']);
        } else {
            unset($values['story']);
        }

        parent::setAttributesFromRequest($values);
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        if (! $this->propagating) {
            $now = Query::prepareDateForDb(new DateTime);
            $columns = [
                'parentId' => $this->parentId,
                'ownerId' => $this->ownerId,
                'formUid' => $this->formUid,
                'goalType' => $this->goalType,
                'goalAmount' => $this->goalAmount,
                'goalCount' => $this->goalCount,
                'startDate' => Query::prepareDateForDb($this->startDate),
                'endDate' => Query::prepareDateForDb($this->endDate),
                'acceptDonations' => $this->acceptDonations,
                'allowFundraisers' => $this->allowFundraisers,
                'approveFundraisers' => $this->approveFundraisers,
                'story' => $this->story,
                'dateUpdated' => $now,
            ];

            if (DB::table(Tables::CAMPAIGNS)->where('id', $this->id)->exists()) {
                DB::table(Tables::CAMPAIGNS)->where('id', $this->id)->update($columns);
            } else {
                DB::table(Tables::CAMPAIGNS)->insert($columns + ['id' => $this->id, 'dateCreated' => $now]);
            }
        }

        parent::afterSave($isNew);
    }

    /** @return list<Field> */
    #[Override]
    protected function metaFieldsNodes(bool $static): array
    {
        $mode = $static ? ControlMode::Disabled : ControlMode::Editable;
        $forms = [['label' => t('Default form', category: 'spare-change'), 'value' => '']];

        foreach (Plugin::getInstance()->forms->getAllForms() as $form) {
            $forms[] = ['label' => $form->name, 'value' => (string) $form->uid];
        }

        $slug = Slug::make('slug')
            ->value(! ElementHelper::isTempSlug($this->slug) ? $this->slug : null)
            ->mode($mode);

        if (! $static) {
            $slug->source('title')->autoGenerate($this->slug === null || ElementHelper::isTempSlug($this->slug));
        }

        $fields = [
            Field::make(t('Slug'))->control($slug),
            Field::make(t('Donation form', category: 'spare-change'))
                ->control(Choice::make('formUid')->options($forms)->value($this->formUid ?? '')->mode($mode)),
            Field::make(t('Goal', category: 'spare-change'))
                ->control(Choice::make('goalType')->options(GoalType::options())->value($this->goalType)->mode($mode)),
            Field::make(t('Goal amount ({currency})', ['currency' => $this->getCurrency()], category: 'spare-change'))
                ->control(Text::make('goalAmountDecimal')->inputMode('decimal')->value($this->getGoalAmountDecimal())->mode($mode)),
            Field::make(t('Goal count', category: 'spare-change'))
                ->instructions(t('For donation- and donor-count goals.', category: 'spare-change'))
                ->control(Number::make('goalCount')->min(0)->value($this->goalCount ?: null)->mode($mode)),
            Field::make(t('Start date', category: 'spare-change'))
                ->control(DateTimeControl::make('startDate')->value($this->startDate)->mode($mode)),
            Field::make(t('End date', category: 'spare-change'))
                ->control(DateTimeControl::make('endDate')->value($this->endDate)->mode($mode)),
            Field::make(t('Accepting donations', category: 'spare-change'))
                ->control(Lightswitch::make('acceptDonations')->value($this->acceptDonations)->mode($mode)),
        ];

        if (Plugin::getInstance()->isPro() && $this->parentId === null) {
            $fields[] = Field::make(t('Supporters can start fundraiser pages', category: 'spare-change'))
                ->control(Lightswitch::make('allowFundraisers')->value($this->allowFundraisers)->mode($mode));
            $fields[] = Field::make(t('Approve fundraiser pages before they go live', category: 'spare-change'))
                ->control(Lightswitch::make('approveFundraisers')->value($this->approveFundraisers)->mode($mode));
        }

        if ($this->parentId !== null) {
            $fields[] = Field::make(t('Fundraiser story', category: 'spare-change'))
                ->control(Textarea::make('story')->rows(6)->value($this->story)->mode($mode));
        }

        return $fields;
    }

    /** @return array<string, string|HtmlString> */
    #[Override]
    protected function metadata(): array
    {
        $metadata = [
            t('Raised', category: 'spare-change') => e($this->getRaised()),
            t('Donations', category: 'spare-change') => (string) $this->donationCount,
            t('Donors', category: 'spare-change') => (string) $this->donorCount,
        ];

        if ($this->getGoal() > 0) {
            $metadata[t('Goal', category: 'spare-change')] = e($this->getGoalLabel().' ('.$this->getPercent(false).'%)');
        }

        if (($parent = $this->getParent()) !== null) {
            $metadata[t('Parent campaign', category: 'spare-change')] = new HtmlString(sprintf('<a href="%s">%s</a>', e((string) $parent->getCpEditUrl()), e((string) $parent->title)));
        }

        if (($owner = $this->getOwner()) !== null) {
            $metadata[t('Fundraiser', category: 'spare-change')] = e((string) $owner->getName());
        }

        return $metadata;
    }

    /** Campaign and fundraiser pages render through Spare Change's front controller. */
    #[Override]
    protected function route(): ?ElementRoute
    {
        if (! $this->previewing && ! in_array($this->getStatus(), [self::STATUS_LIVE, self::STATUS_UPCOMING, self::STATUS_ENDED], true)) {
            return null;
        }

        return new ElementRoute(FrontController::class.'@campaign');
    }

    /**
     * Craft's own element editor (`edit/{id}`). 5.x's `spare-change/campaigns/{id}` redirects here,
     * so old bookmarks still land.
     */
    #[Override]
    protected function cpEditUrl(): ?string
    {
        return ElementHelper::elementEditorUrl($this, false);
    }

    #[Override]
    protected function attributeHtml(string $attribute): string|Stringable
    {
        return match ($attribute) {
            'raised' => e($this->getRaised()),
            'progress' => $this->getGoal() > 0
                ? new HtmlString(sprintf('<span title="%s">%d%%</span>', e($this->getGoalLabel()), $this->getPercent(false)))
                : '',
            'donationCount' => (string) $this->donationCount,
            'donorCount' => (string) $this->donorCount,
            'parent' => ($p = $this->getParent()) !== null
                ? new HtmlString(sprintf('<a href="%s">%s</a>', e((string) $p->getCpEditUrl()), e((string) $p->title)))
                : '',
            'owner' => e((string) $this->getOwner()?->getName()),
            default => parent::attributeHtml($attribute),
        };
    }
}
