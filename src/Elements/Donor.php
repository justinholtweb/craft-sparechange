<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements;

use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Queries\DonorQuery;
use JustinHoltWeb\SpareChange\Elements\Validation\DonorRules;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Plugin;
use Override;
use Stringable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * A donor: one per normalised email address, optionally linked to a Craft user.
 *
 * Most donors never have an account, so the email and name are columns rather than a user. The
 * lifetime figures are recomputed from the ledger (never incremented), so they can be rebuilt
 * at any time and a re-processed webhook cannot inflate them.
 */
#[Ruleset(DonorRules::class)] // @phpstan-ignore argument.type
class Donor extends Element
{
    /** What a request may set. */
    public const EDITABLE = ['email', 'firstName', 'lastName', 'phone', 'address'];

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
    private array $address = [];

    /** @var array<string,string> gateway key ("stripe:test") => customer id */
    private array $gatewayRefs = [];

    #[Override]
    public static function displayName(): string
    {
        return t('Donor', category: 'spare-change');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('donor', category: 'spare-change');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Donors', category: 'spare-change');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('donors', category: 'spare-change');
    }

    #[Override]
    public static function refHandle(): ?string
    {
        return 'donor';
    }

    #[Override]
    public static function hasStatuses(): bool
    {
        return false;
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return false;
    }

    #[Override]
    public static function find(): DonorQuery
    {
        return new DonorQuery;
    }

    /** @return array<int, mixed> */
    #[Override]
    protected static function defineSources(string $context): array
    {
        return [
            ['key' => '*', 'label' => t('All donors', category: 'spare-change'), 'criteria' => [], 'defaultSort' => ['lastDonationAt', 'desc']],
            ['key' => 'withAccounts', 'label' => t('With accounts', category: 'spare-change'), 'criteria' => ['hasUser' => true]],
            ['key' => 'anonymized', 'label' => t('Anonymized', category: 'spare-change'), 'criteria' => ['anonymized' => true]],
        ];
    }

    /** @return array<string, array{label: string}> */
    #[Override]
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

    /** @return string[] */
    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['email', 'lifetime', 'donationCount', 'lastDonationAt'];
    }

    /** @return array<int|string, mixed> */
    #[Override]
    protected static function defineSortOptions(): array
    {
        $t = Tables::DONORS;

        return [
            ['label' => t('Last name', category: 'spare-change'), 'orderBy' => "$t.lastName", 'attribute' => 'lastName'],
            ['label' => t('Email'), 'orderBy' => "$t.email", 'attribute' => 'email'],
            ['label' => t('Lifetime giving', category: 'spare-change'), 'orderBy' => "$t.lifetimeAmount", 'attribute' => 'lifetime', 'defaultDir' => 'desc'],
            ['label' => t('Donations', category: 'spare-change'), 'orderBy' => "$t.donationCount", 'attribute' => 'donationCount', 'defaultDir' => 'desc'],
            ['label' => t('Last gift', category: 'spare-change'), 'orderBy' => "$t.lastDonationAt", 'attribute' => 'lastDonationAt', 'defaultDir' => 'desc'],
            'dateCreated' => t('Date Created'),
        ];
    }

    /** @return string[] */
    #[Override]
    protected static function defineSearchableAttributes(): array
    {
        return ['email', 'firstName', 'lastName'];
    }

    /** Donors are never deleted from the index: erasure is anonymization, which keeps the ledger whole. */
    #[Override]
    protected static function defineActions(string $source): array
    {
        return [];
    }

    /** Lower-cased and trimmed: the one identity key for a donor. */
    public static function normalizeEmail(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return $email !== '' ? $email : null;
    }

    public function getName(): string
    {
        if ($this->anonymizedAt !== null) {
            return t('Anonymized donor', category: 'spare-change');
        }

        $name = trim(($this->firstName ?? '').' '.($this->lastName ?? ''));

        return $name !== '' ? $name : (string) $this->email;
    }

    /** @return array<string,string> */
    public function getAddress(): array
    {
        return $this->address;
    }

    public function setAddress(mixed $value): void
    {
        $this->address = self::stringMap($value);
    }

    /** @return array<string,string> */
    public function getGatewayRefs(): array
    {
        return $this->gatewayRefs;
    }

    public function setGatewayRefs(mixed $value): void
    {
        $this->gatewayRefs = self::stringMap($value);
    }

    public function getGatewayRef(string $key): ?string
    {
        return $this->gatewayRefs[$key] ?? null;
    }

    public function setGatewayRef(string $key, string $ref): void
    {
        $this->gatewayRefs[$key] = $ref;
    }

    public function getUser(): ?User
    {
        return $this->userId !== null ? Users::getUserById($this->userId) : null;
    }

    public function getLifetime(): string
    {
        return Money::format($this->lifetimeAmount, Plugin::getInstance()->getSettings()->getBaseCurrency());
    }

    public function getIsAnonymized(): bool
    {
        return $this->anonymizedAt !== null;
    }

    #[Override]
    public function getPostEditUrl(): ?string
    {
        return cp_url('spare-change/donors');
    }

    #[Override]
    public function canView(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_VIEW_DONORS);
    }

    #[Override]
    public function canSave(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE_DONORS);
    }

    #[Override]
    public function canDelete(User $user): bool
    {
        return false;
    }

    #[Override]
    public function canDuplicate(User $user): bool
    {
        return false;
    }

    /**
     * What a request may set on a donor: the contact details. Craft 5's `safe` rules did this;
     * Craft 6's editor sets every posted attribute, so without it a post could link a user, fake
     * lifetime totals or clear an anonymization. An anonymized donor takes no edits at all.
     *
     * @param  array<string, mixed>  $values
     */
    #[Override]
    public function setAttributesFromRequest(array $values): void
    {
        if ($this->anonymizedAt !== null) {
            return;
        }

        parent::setAttributesFromRequest(array_intersect_key($values, array_flip(self::EDITABLE)));
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        if (! $this->propagating) {
            $this->emailNormalized = self::normalizeEmail($this->email);
            $now = Query::prepareDateForDb(new DateTime);
            $columns = [
                'userId' => $this->userId,
                'email' => $this->email,
                'emailNormalized' => $this->emailNormalized,
                'firstName' => $this->firstName,
                'lastName' => $this->lastName,
                'phone' => $this->phone,
                'address' => $this->address !== [] ? json_encode($this->address, JSON_THROW_ON_ERROR) : null,
                'gatewayRefs' => $this->gatewayRefs !== [] ? json_encode($this->gatewayRefs, JSON_THROW_ON_ERROR) : null,
                'giftAidDeclaredAt' => Query::prepareDateForDb($this->giftAidDeclaredAt),
                'erasureRequestedAt' => Query::prepareDateForDb($this->erasureRequestedAt),
                'anonymizedAt' => Query::prepareDateForDb($this->anonymizedAt),
                'dateUpdated' => $now,
            ];

            if (DB::table(Tables::DONORS)->where('id', $this->id)->exists()) {
                DB::table(Tables::DONORS)->where('id', $this->id)->update($columns);
            } else {
                DB::table(Tables::DONORS)->insert($columns + ['id' => $this->id, 'dateCreated' => $now]);
            }
        }

        parent::afterSave($isNew);
    }

    #[Override]
    protected function uiLabel(): ?string
    {
        return $this->getName();
    }

    #[Override]
    protected function cpEditUrl(): ?string
    {
        return cp_url('spare-change/donors/'.$this->id);
    }

    #[Override]
    protected function attributeHtml(string $attribute): string|Stringable
    {
        return match ($attribute) {
            'email' => e((string) $this->email),
            'lifetime' => e($this->getLifetime()),
            'donationCount' => (string) $this->donationCount,
            'user' => ($u = $this->getUser()) !== null
                ? new HtmlString(sprintf('<a href="%s">%s</a>', e((string) $u->getCpEditUrl()), e((string) $u->username)))
                : '',
            default => parent::attributeHtml($attribute),
        };
    }

    /** @return array<string,string> */
    private static function stringMap(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        return is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : [];
    }
}
