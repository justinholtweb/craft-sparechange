<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements;

use craft\base\Element;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use DateTime;
use JustinHoltWeb\SpareChange\Elements\Queries\DonorQuery;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Database\Tables;

use function CraftCms\Cms\t;

/**
 * A donor: one per normalised email address, optionally linked to a Craft user.
 *
 * Most donors never have an account, so the email and name are columns rather than a user. The
 * lifetime figures are recomputed from the ledger (never incremented), so they can be rebuilt
 * at any time and a re-processed webhook cannot inflate them.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Donor extends Element
{
    // Properties
    // =========================================================================

    public ?int $userId = null;
    public ?string $email = null;
    public ?string $emailNormalized = null;
    public ?string $firstName = null;
    public ?string $lastName = null;
    public ?string $phone = null;
    public int $lifetimeAmount = 0;
    public int $donationCount = 0;
    public ?DateTime $firstDonationAt = null;
    public ?DateTime $lastDonationAt = null;
    public ?DateTime $giftAidDeclaredAt = null;
    public ?DateTime $erasureRequestedAt = null;
    public ?DateTime $anonymizedAt = null;

    /** @var array<string,string> */
    private array $_address = [];

    /** @var array<string,string> gateway key ("stripe:test") => customer id */
    private array $_gatewayRefs = [];

    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return t('Donor', category: 'spare-change');
    }

    public static function lowerDisplayName(): string
    {
        return t('donor', category: 'spare-change');
    }

    public static function pluralDisplayName(): string
    {
        return t('Donors', category: 'spare-change');
    }

    public static function pluralLowerDisplayName(): string
    {
        return t('donors', category: 'spare-change');
    }

    public static function refHandle(): ?string
    {
        return 'donor';
    }

    public static function hasStatuses(): bool
    {
        return false;
    }

    public static function isLocalized(): bool
    {
        return false;
    }

    /**
     * @return DonorQuery
     */
    public static function find(): DonorQuery
    {
        return new DonorQuery(static::class);
    }

    protected static function defineSources(string $context): array
    {
        return [
            ['key' => '*', 'label' => t('All donors', category: 'spare-change'), 'criteria' => [], 'defaultSort' => ['lastDonationAt', 'desc']],
            ['key' => 'withAccounts', 'label' => t('With accounts', category: 'spare-change'), 'criteria' => ['hasUser' => true]],
            ['key' => 'anonymized', 'label' => t('Anonymized', category: 'spare-change'), 'criteria' => ['anonymized' => true]],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'email' => ['label' => t('Email')],
            'lifetime' => ['label' => t('Lifetime giving', category: 'spare-change')],
            'donationCount' => ['label' => t('Donations', category: 'spare-change')],
            'firstDonationAt' => ['label' => t('First gift', category: 'spare-change')],
            'lastDonationAt' => ['label' => t('Last gift', category: 'spare-change')],
            'user' => ['label' => t('User')],
            'dateCreated' => ['label' => t('Date Created')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['email', 'lifetime', 'donationCount', 'lastDonationAt'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            ['label' => t('Last name', category: 'spare-change'), 'orderBy' => 'sparechange_donors.lastName', 'attribute' => 'lastName'],
            ['label' => t('Email'), 'orderBy' => 'sparechange_donors.email', 'attribute' => 'email'],
            ['label' => t('Lifetime giving', category: 'spare-change'), 'orderBy' => 'sparechange_donors.lifetimeAmount', 'attribute' => 'lifetime'],
            ['label' => t('Donations', category: 'spare-change'), 'orderBy' => 'sparechange_donors.donationCount', 'attribute' => 'donationCount'],
            ['label' => t('Last gift', category: 'spare-change'), 'orderBy' => 'sparechange_donors.lastDonationAt', 'attribute' => 'lastDonationAt'],
            'dateCreated' => t('Date Created'),
        ];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['email', 'firstName', 'lastName'];
    }

    /**
     * Lower-cased, trimmed — the one identity key for a donor.
     */
    public static function normalizeEmail(?string $email): ?string
    {
        $email = mb_strtolower(trim((string)$email));

        return $email !== '' ? $email : null;
    }

    // Public Methods
    // =========================================================================

    public function getName(): string
    {
        if ($this->anonymizedAt !== null) {
            return t('Anonymized donor', category: 'spare-change');
        }

        $name = trim(($this->firstName ?? '') . ' ' . ($this->lastName ?? ''));

        return $name !== '' ? $name : (string)$this->email;
    }

    /** @return array<string,string> */
    public function getAddress(): array
    {
        return $this->_address;
    }

    public function setAddress(mixed $value): void
    {
        $value = is_string($value) ? Json::decodeIfJson($value) : $value;
        $this->_address = is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : [];
    }

    /** @return array<string,string> */
    public function getGatewayRefs(): array
    {
        return $this->_gatewayRefs;
    }

    public function setGatewayRefs(mixed $value): void
    {
        $value = is_string($value) ? Json::decodeIfJson($value) : $value;
        $this->_gatewayRefs = is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : [];
    }

    public function getGatewayRef(string $key): ?string
    {
        return $this->_gatewayRefs[$key] ?? null;
    }

    public function setGatewayRef(string $key, string $ref): void
    {
        $this->_gatewayRefs[$key] = $ref;
    }

    public function getUser(): ?User
    {
        return $this->userId !== null ? Craft::$app->getUsers()->getUserById($this->userId) : null;
    }

    public function getLifetime(): string
    {
        return Money::format($this->lifetimeAmount, Plugin::getInstance()->getSettings()->getBaseCurrency());
    }

    public function getIsAnonymized(): bool
    {
        return $this->anonymizedAt !== null;
    }

    public function getPostEditUrl(): ?string
    {
        return UrlHelper::cpUrl('spare-change/donors');
    }

    // Authorization
    // -------------------------------------------------------------------------

    public function canView(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_VIEW_DONORS);
    }

    public function canSave(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE_DONORS);
    }

    public function canDelete(User $user): bool
    {
        return false;
    }

    public function canDuplicate(User $user): bool
    {
        return false;
    }

    // Events
    // -------------------------------------------------------------------------

    public function beforeValidate(): bool
    {
        $this->emailNormalized = self::normalizeEmail($this->email);

        return parent::beforeValidate();
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $now = Db::prepareDateForDb(new DateTime());
            $columns = [
                'userId' => $this->userId,
                'email' => $this->email,
                'emailNormalized' => self::normalizeEmail($this->email),
                'firstName' => $this->firstName,
                'lastName' => $this->lastName,
                'phone' => $this->phone,
                'address' => $this->_address !== [] ? Json::encode($this->_address) : null,
                'gatewayRefs' => $this->_gatewayRefs !== [] ? Json::encode($this->_gatewayRefs) : null,
                'giftAidDeclaredAt' => Db::prepareDateForDb($this->giftAidDeclaredAt),
                'erasureRequestedAt' => Db::prepareDateForDb($this->erasureRequestedAt),
                'anonymizedAt' => Db::prepareDateForDb($this->anonymizedAt),
                'dateUpdated' => $now,
            ];

            $exists = (new \craft\db\Query())->from(Table::DONORS)->where(['id' => $this->id])->exists();

            if ($exists) {
                Db::update(Table::DONORS, $columns, ['id' => $this->id]);
            } else {
                Db::insert(Table::DONORS, $columns + ['id' => $this->id, 'dateCreated' => $now]);
            }
        }

        parent::afterSave($isNew);
    }

    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['email', 'firstName', 'lastName', 'phone', 'address'], 'safe'];
        $rules[] = [['email'], 'email', 'skipOnEmpty' => true];
        $rules[] = [['firstName', 'lastName', 'email'], 'string', 'max' => 255];
        $rules[] = [['emailNormalized'], function(string $attribute) {
            if ($this->emailNormalized === null) {
                return;
            }

            $taken = (new \craft\db\Query())
                ->from(Table::DONORS)
                ->where(['emailNormalized' => $this->emailNormalized])
                ->andFilterWhere(['not', ['id' => $this->id]])
                ->exists();

            if ($taken) {
                $this->addError('email', t('Another donor already uses this email address.', category: 'spare-change'));
            }
        }];

        return $rules;
    }

    protected function uiLabel(): ?string
    {
        return $this->getName();
    }

    protected function cpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('spare-change/donors/' . $this->id);
    }

    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'email' => Html::encode((string)$this->email),
            'lifetime' => Html::encode($this->getLifetime()),
            'donationCount' => (string)$this->donationCount,
            'user' => ($u = $this->getUser()) !== null ? Html::a(Html::encode((string)$u->username), $u->getCpEditUrl()) : '',
            default => parent::attributeHtml($attribute),
        };
    }
}
