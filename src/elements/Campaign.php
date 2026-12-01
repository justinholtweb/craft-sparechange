<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\elements;

use Craft;
use craft\base\Element;
use craft\elements\User;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use DateTime;
use justinholtweb\sparechange\elements\db\CampaignQuery;
use justinholtweb\sparechange\enums\GoalType;
use justinholtweb\sparechange\helpers\Money;
use justinholtweb\sparechange\models\DonationForm;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

/**
 * A fundraising campaign: a page, a goal and a running total.
 *
 * Content, not configuration — fundraising staff create campaigns in production, and in Pro
 * supporters create their own peer-to-peer pages, which are campaigns with a `parentId`. A
 * fundraiser page's gifts count towards its own goal *and* its parent's.
 *
 * The totals (`raisedAmount`, `donationCount`, `donorCount`) are denormalised and recomputed from
 * the ledger whenever a donation to the campaign changes state, so a progress bar is one column
 * read and the number is always derivable again from the donations.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Campaign extends Element
{
    // Constants
    // =========================================================================

    public const STATUS_LIVE = 'live';
    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_ENDED = 'ended';
    public const STATUS_PENDING_APPROVAL = 'pendingApproval';

    // Properties
    // =========================================================================

    /** The parent campaign, for a peer-to-peer fundraiser page. */
    public ?int $parentId = null;

    /** The user who owns a fundraiser page. */
    public ?int $ownerId = null;

    /** The donation form this campaign's page uses (uid of a form in project config). */
    public ?string $formUid = null;

    public string $goalType = 'amount';

    /** Goal in the base currency's minor units, for amount goals. */
    public int $goalAmount = 0;

    /** Goal for donation- and donor-count goals. */
    public int $goalCount = 0;

    public ?DateTime $startDate = null;
    public ?DateTime $endDate = null;
    public bool $acceptDonations = true;

    /** Supporters may start fundraiser pages under this campaign (Pro). */
    public bool $allowFundraisers = false;

    /** New fundraiser pages wait for a member of staff before going live. */
    public bool $approveFundraisers = true;

    /** Plain-text story, used by fundraiser pages (which have no field layout of their own). */
    public ?string $story = null;

    public int $raisedAmount = 0;
    public int $donationCount = 0;
    public int $donorCount = 0;

    /** Set when the editor posted a goal that isn't an amount; reported by validation. */
    private bool $_goalAmountInvalid = false;

    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('spare-change', 'Campaign');
    }

    public static function lowerDisplayName(): string
    {
        return Craft::t('spare-change', 'campaign');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('spare-change', 'Campaigns');
    }

    public static function pluralLowerDisplayName(): string
    {
        return Craft::t('spare-change', 'campaigns');
    }

    public static function refHandle(): ?string
    {
        return 'campaign';
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function hasUris(): bool
    {
        return true;
    }

    public static function isLocalized(): bool
    {
        return false;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    /** Drafts give the editor autosave and a fresh-draft "New campaign" flow. */
    public static function hasDrafts(): bool
    {
        return true;
    }

    public static function statuses(): array
    {
        return [
            self::STATUS_LIVE => ['label' => Craft::t('spare-change', 'Live'), 'color' => 'green'],
            self::STATUS_UPCOMING => ['label' => Craft::t('spare-change', 'Upcoming'), 'color' => 'orange'],
            self::STATUS_ENDED => ['label' => Craft::t('spare-change', 'Ended'), 'color' => 'gray'],
            self::STATUS_PENDING_APPROVAL => ['label' => Craft::t('spare-change', 'Awaiting approval'), 'color' => 'blue'],
            self::STATUS_DISABLED => ['label' => Craft::t('app', 'Disabled'), 'color' => 'gray'],
        ];
    }

    /**
     * @return CampaignQuery
     */
    public static function find(): CampaignQuery
    {
        return new CampaignQuery(static::class);
    }

    protected static function defineSources(string $context): array
    {
        $sources = [
            [
                'key' => '*',
                'label' => Craft::t('spare-change', 'All campaigns'),
                'criteria' => ['parentId' => ':empty:'],
                'defaultSort' => ['dateCreated', 'desc'],
            ],
        ];

        if (Plugin::getInstance()?->isPro()) {
            $sources[] = [
                'key' => 'fundraisers',
                'label' => Craft::t('spare-change', 'Fundraiser pages'),
                'criteria' => ['parentId' => ':notempty:'],
                'defaultSort' => ['dateCreated', 'desc'],
            ];
        }

        return $sources;
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'raised' => ['label' => Craft::t('spare-change', 'Raised')],
            'progress' => ['label' => Craft::t('spare-change', 'Progress')],
            'donationCount' => ['label' => Craft::t('spare-change', 'Donations')],
            'donorCount' => ['label' => Craft::t('spare-change', 'Donors')],
            'startDate' => ['label' => Craft::t('spare-change', 'Starts')],
            'endDate' => ['label' => Craft::t('spare-change', 'Ends')],
            'parent' => ['label' => Craft::t('spare-change', 'Parent campaign')],
            'owner' => ['label' => Craft::t('spare-change', 'Fundraiser')],
            'uri' => ['label' => Craft::t('app', 'URI')],
            'dateCreated' => ['label' => Craft::t('app', 'Date Created')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return $source === 'fundraisers'
            ? ['parent', 'owner', 'raised', 'progress', 'donationCount']
            : ['raised', 'progress', 'donationCount', 'donorCount', 'endDate'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            'title' => Craft::t('app', 'Title'),
            [
                'label' => Craft::t('spare-change', 'Raised'),
                'orderBy' => 'sparechange_campaigns.raisedAmount',
                'attribute' => 'raised',
            ],
            [
                'label' => Craft::t('spare-change', 'Donations'),
                'orderBy' => 'sparechange_campaigns.donationCount',
                'attribute' => 'donationCount',
            ],
            [
                'label' => Craft::t('spare-change', 'Ends'),
                'orderBy' => 'sparechange_campaigns.endDate',
                'attribute' => 'endDate',
            ],
            'dateCreated' => Craft::t('app', 'Date Created'),
        ];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['story'];
    }

    // Public Methods
    // =========================================================================

    public function getStatus(): ?string
    {
        $status = parent::getStatus();

        if ($status !== self::STATUS_ENABLED) {
            return $this->parentId !== null && $status === self::STATUS_DISABLED && !$this->getIsApproved()
                ? self::STATUS_PENDING_APPROVAL
                : $status;
        }

        $now = new DateTime();

        if ($this->startDate !== null && $this->startDate > $now) {
            return self::STATUS_UPCOMING;
        }

        if ($this->endDate !== null && $this->endDate <= $now) {
            return self::STATUS_ENDED;
        }

        return self::STATUS_LIVE;
    }

    /**
     * Fundraiser pages are created disabled when the parent wants to approve them; "approved"
     * means somebody has enabled it at least once, recorded as the element being enabled.
     */
    public function getIsApproved(): bool
    {
        return $this->enabled;
    }

    /** Whether the campaign takes gifts right now. */
    public function getIsAcceptingDonations(): bool
    {
        if (!$this->acceptDonations || $this->getStatus() !== self::STATUS_LIVE) {
            return false;
        }

        $parent = $this->getParent();

        return $parent === null || $parent->getIsAcceptingDonations();
    }

    public function getGoalType(): GoalType
    {
        return GoalType::tryFrom($this->goalType) ?? GoalType::None;
    }

    /** The goal in whatever unit it counts, or 0 for none. */
    public function getGoal(): int
    {
        return match ($this->getGoalType()) {
            GoalType::Amount => $this->goalAmount,
            GoalType::Donations, GoalType::Donors => $this->goalCount,
            GoalType::None => 0,
        };
    }

    /** Progress towards the goal in the goal's own unit. */
    public function getProgressValue(): int
    {
        return match ($this->getGoalType()) {
            GoalType::Amount => $this->raisedAmount,
            GoalType::Donations => $this->donationCount,
            GoalType::Donors => $this->donorCount,
            GoalType::None => $this->raisedAmount,
        };
    }

    /** Percentage of the goal reached, 0–100 for the bar (the real figure can exceed 100). */
    public function getPercent(bool $capped = true): int
    {
        $goal = $this->getGoal();

        if ($goal <= 0) {
            return 0;
        }

        $percent = (int)floor($this->getProgressValue() * 100 / $goal);

        return $capped ? max(0, min(100, $percent)) : max(0, $percent);
    }

    public function getCurrency(): string
    {
        return Plugin::getInstance()->getSettings()->getBaseCurrency();
    }

    /** The amount raised, formatted. */
    public function getRaised(): string
    {
        return Money::format($this->raisedAmount, $this->getCurrency(), true);
    }

    /** The goal formatted for people: "$10,000", "500 donations", "200 donors". */
    public function getGoalLabel(): string
    {
        return match ($this->getGoalType()) {
            GoalType::Amount => Money::format($this->goalAmount, $this->getCurrency(), true),
            GoalType::Donations => Craft::t('spare-change', '{n, plural, =1{# donation} other{# donations}}', ['n' => $this->goalCount]),
            GoalType::Donors => Craft::t('spare-change', '{n, plural, =1{# donor} other{# donors}}', ['n' => $this->goalCount]),
            GoalType::None => '',
        };
    }

    /** The goal amount as a decimal string, for the editor. */
    public function getGoalAmountDecimal(): string
    {
        return $this->goalAmount > 0 ? Money::toDecimal($this->goalAmount, $this->getCurrency()) : '';
    }

    /** The editor posts the goal as a decimal; store it as minor units. */
    public function setGoalAmountDecimal(mixed $value): void
    {
        $value = trim((string)$value);

        try {
            $this->goalAmount = $value === '' ? 0 : max(0, Money::toMinor($value, $this->getCurrency()));
            $this->_goalAmountInvalid = false;
        } catch (\InvalidArgumentException) {
            $this->_goalAmountInvalid = true;
        }
    }

    public function getParent(): ?self
    {
        if ($this->parentId === null) {
            return null;
        }

        return self::find()->id($this->parentId)->status(null)->one();
    }

    public function getOwner(): ?User
    {
        return $this->ownerId !== null ? Craft::$app->getUsers()->getUserById($this->ownerId) : null;
    }

    /** Whether this is a supporter's fundraiser page. */
    public function getIsFundraiser(): bool
    {
        return $this->parentId !== null;
    }

    /**
     * The donation form: the campaign's own, its parent's for a fundraiser page, or the first form.
     */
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
     * Live fundraiser pages under this campaign, most raised first.
     *
     * @return self[]
     */
    public function getFundraisers(int $limit = 10): array
    {
        return self::find()
            ->parentId($this->id)
            ->orderBy(['sparechange_campaigns.raisedAmount' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    /** The story as safe HTML: escaped, paragraphs from blank lines. Never raw. */
    public function getStoryHtml(): \Twig\Markup
    {
        $paragraphs = preg_split('/\R{2,}/', trim((string)$this->story)) ?: [];
        $html = '';

        foreach ($paragraphs as $paragraph) {
            if (trim($paragraph) !== '') {
                $html .= '<p>' . nl2br(Html::encode(trim($paragraph))) . "</p>\n";
            }
        }

        return new \Twig\Markup($html, 'UTF-8');
    }

    public function getUriFormat(): ?string
    {
        $settings = Plugin::getInstance()->getSettings();
        $format = $this->parentId !== null ? $settings->fundraiserUriFormat : $settings->campaignUriFormat;
        $format = trim($format, '/');

        return $format !== '' ? $format : null;
    }

    public function getFieldLayout(): ?FieldLayout
    {
        return Craft::$app->getFields()->getLayoutByType(self::class);
    }

    public function getPostEditUrl(): ?string
    {
        return UrlHelper::cpUrl('spare-change/campaigns');
    }

    // Authorization
    // -------------------------------------------------------------------------

    public function canView(User $user): bool
    {
        return parent::canView($user) || $user->can(Plugin::PERMISSION_MANAGE_CAMPAIGNS) || $user->can(Plugin::PERMISSION_VIEW_DONATIONS);
    }

    public function canSave(User $user): bool
    {
        return parent::canSave($user) || $user->can(Plugin::PERMISSION_MANAGE_CAMPAIGNS);
    }

    public function canDuplicate(User $user): bool
    {
        return $this->canSave($user);
    }

    public function canDelete(User $user): bool
    {
        return parent::canDelete($user) || $user->can(Plugin::PERMISSION_DELETE_CAMPAIGNS);
    }

    public function canCreateDrafts(User $user): bool
    {
        return $this->canSave($user);
    }

    // Editing
    // -------------------------------------------------------------------------

    public function setAttributes($values, $safeOnly = true): void
    {
        if (is_array($values)) {
            foreach (['goalCount'] as $int) {
                if (array_key_exists($int, $values)) {
                    $values[$int] = is_numeric($values[$int]) ? (int)$values[$int] : 0;
                }
            }

            foreach (['acceptDonations', 'allowFundraisers', 'approveFundraisers'] as $bool) {
                if (array_key_exists($bool, $values)) {
                    $values[$bool] = (bool)$values[$bool];
                }
            }

            foreach (['startDate', 'endDate'] as $date) {
                if (array_key_exists($date, $values) && !$values[$date] instanceof DateTime) {
                    $values[$date] = \craft\helpers\DateTimeHelper::toDateTime($values[$date]) ?: null;
                }
            }

            if (array_key_exists('formUid', $values) && $values['formUid'] === '') {
                $values['formUid'] = null;
            }
        }

        parent::setAttributes($values, $safeOnly);
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['goalType', 'goalCount', 'startDate', 'endDate', 'acceptDonations', 'allowFundraisers', 'approveFundraisers', 'formUid', 'story', 'goalAmountDecimal'], 'safe'];
        $rules[] = [['goalType'], 'in', 'range' => array_map(static fn(GoalType $t) => $t->value, GoalType::cases())];
        $rules[] = [['goalCount'], 'integer', 'min' => 0];
        $rules[] = [['story'], 'string', 'max' => 20000];
        $rules[] = [['formUid'], function(string $attribute) {
            if ($this->formUid !== null && Plugin::getInstance()->forms->getFormByUid($this->formUid) === null) {
                $this->addError($attribute, Craft::t('spare-change', 'Choose a donation form that exists.'));
            }
        }];
        $rules[] = [['goalAmount'], function(string $attribute) {
            if ($this->_goalAmountInvalid) {
                $this->addError($attribute, Craft::t('spare-change', 'Enter the goal as an amount, like 5000 or 5000.00.'));
            }
        }, 'skipOnEmpty' => false];
        $rules[] = [['endDate'], function(string $attribute) {
            if ($this->startDate !== null && $this->endDate !== null && $this->endDate <= $this->startDate) {
                $this->addError($attribute, Craft::t('spare-change', 'The campaign must end after it starts.'));
            }
        }];

        return $rules;
    }

    protected function metaFieldsHtml(bool $static): string
    {
        $forms = [['label' => Craft::t('spare-change', 'Default form'), 'value' => '']];

        foreach (Plugin::getInstance()->forms->getAllForms() as $form) {
            $forms[] = ['label' => $form->name, 'value' => $form->uid];
        }

        $fields = [
            $this->slugFieldHtml($static),
            Cp::selectFieldHtml([
                'label' => Craft::t('spare-change', 'Donation form'),
                'id' => 'formUid',
                'name' => 'formUid',
                'value' => $this->formUid ?? '',
                'options' => $forms,
                'disabled' => $static,
            ]),
            Cp::selectFieldHtml([
                'label' => Craft::t('spare-change', 'Goal'),
                'id' => 'goalType',
                'name' => 'goalType',
                'value' => $this->goalType,
                'options' => GoalType::options(),
                'disabled' => $static,
            ]),
            Cp::textFieldHtml([
                'label' => Craft::t('spare-change', 'Goal amount ({currency})', ['currency' => $this->getCurrency()]),
                'id' => 'goalAmountDecimal',
                'name' => 'goalAmountDecimal',
                'value' => $this->getGoalAmountDecimal(),
                'inputmode' => 'decimal',
                'errors' => $this->getErrors('goalAmount'),
                'disabled' => $static,
            ]),
            Cp::textFieldHtml([
                'label' => Craft::t('spare-change', 'Goal count'),
                'instructions' => Craft::t('spare-change', 'For donation- and donor-count goals.'),
                'id' => 'goalCount',
                'name' => 'goalCount',
                'type' => 'number',
                'min' => 0,
                'value' => $this->goalCount ?: '',
                'disabled' => $static,
            ]),
            Cp::dateTimeFieldHtml([
                'label' => Craft::t('spare-change', 'Start date'),
                'id' => 'startDate',
                'name' => 'startDate',
                'value' => $this->startDate,
                'disabled' => $static,
            ]),
            Cp::dateTimeFieldHtml([
                'label' => Craft::t('spare-change', 'End date'),
                'id' => 'endDate',
                'name' => 'endDate',
                'value' => $this->endDate,
                'errors' => $this->getErrors('endDate'),
                'disabled' => $static,
            ]),
            Cp::lightswitchFieldHtml([
                'label' => Craft::t('spare-change', 'Accepting donations'),
                'id' => 'acceptDonations',
                'name' => 'acceptDonations',
                'on' => $this->acceptDonations,
                'disabled' => $static,
            ]),
        ];

        if (Plugin::getInstance()->isPro() && $this->parentId === null) {
            $fields[] = Cp::lightswitchFieldHtml([
                'label' => Craft::t('spare-change', 'Supporters can start fundraiser pages'),
                'id' => 'allowFundraisers',
                'name' => 'allowFundraisers',
                'on' => $this->allowFundraisers,
                'disabled' => $static,
            ]);
            $fields[] = Cp::lightswitchFieldHtml([
                'label' => Craft::t('spare-change', 'Approve fundraiser pages before they go live'),
                'id' => 'approveFundraisers',
                'name' => 'approveFundraisers',
                'on' => $this->approveFundraisers,
                'disabled' => $static,
            ]);
        }

        if ($this->parentId !== null) {
            $fields[] = Cp::textareaFieldHtml([
                'label' => Craft::t('spare-change', 'Fundraiser story'),
                'id' => 'story',
                'name' => 'story',
                'value' => $this->story,
                'rows' => 6,
                'disabled' => $static,
            ]);
        }

        return implode("\n", $fields) . parent::metaFieldsHtml($static);
    }

    protected function metadata(): array
    {
        $metadata = [
            Craft::t('spare-change', 'Raised') => $this->getRaised(),
            Craft::t('spare-change', 'Donations') => (string)$this->donationCount,
            Craft::t('spare-change', 'Donors') => (string)$this->donorCount,
        ];

        if ($this->getGoal() > 0) {
            $metadata[Craft::t('spare-change', 'Goal')] = $this->getGoalLabel() . ' (' . $this->getPercent(false) . '%)';
        }

        if (($parent = $this->getParent()) !== null) {
            $metadata[Craft::t('spare-change', 'Parent campaign')] = Html::a(Html::encode((string)$parent->title), $parent->getCpEditUrl());
        }

        if (($owner = $this->getOwner()) !== null) {
            $metadata[Craft::t('spare-change', 'Fundraiser')] = Html::encode((string)$owner->getName());
        }

        return $metadata;
    }

    // Events
    // -------------------------------------------------------------------------

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $now = Db::prepareDateForDb(new DateTime());
            $columns = [
                'parentId' => $this->parentId,
                'ownerId' => $this->ownerId,
                'formUid' => $this->formUid,
                'goalType' => $this->goalType,
                'goalAmount' => $this->goalAmount,
                'goalCount' => $this->goalCount,
                'startDate' => Db::prepareDateForDb($this->startDate),
                'endDate' => Db::prepareDateForDb($this->endDate),
                'acceptDonations' => $this->acceptDonations,
                'allowFundraisers' => $this->allowFundraisers,
                'approveFundraisers' => $this->approveFundraisers,
                'story' => $this->story,
                'dateUpdated' => $now,
            ];

            $exists = (new \craft\db\Query())->from(Table::CAMPAIGNS)->where(['id' => $this->id])->exists();

            if ($exists) {
                Db::update(Table::CAMPAIGNS, $columns, ['id' => $this->id]);
            } else {
                Db::insert(Table::CAMPAIGNS, $columns + ['id' => $this->id, 'dateCreated' => $now]);
            }
        }

        parent::afterSave($isNew);
    }

    // Protected Methods
    // =========================================================================

    protected function route(): array|string|null
    {
        if (!$this->previewing && !in_array($this->getStatus(), [self::STATUS_LIVE, self::STATUS_UPCOMING, self::STATUS_ENDED], true)) {
            return null;
        }

        return ['spare-change/front/campaign', ['campaignId' => $this->id]];
    }

    protected function cpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('spare-change/campaigns/' . $this->getCanonicalId());
    }

    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'raised' => Html::encode($this->getRaised()),
            'progress' => $this->getGoal() > 0
                ? Html::tag('span', $this->getPercent(false) . '%', ['title' => $this->getGoalLabel()])
                : '',
            'donationCount' => (string)$this->donationCount,
            'donorCount' => (string)$this->donorCount,
            'parent' => ($p = $this->getParent()) !== null ? Html::a(Html::encode((string)$p->title), $p->getCpEditUrl()) : '',
            'owner' => Html::encode((string)$this->getOwner()?->getName()),
            default => parent::attributeHtml($attribute),
        };
    }
}
