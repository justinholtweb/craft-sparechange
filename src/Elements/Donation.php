<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements;

use craft\base\Element;
use craft\elements\User;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use DateTime;
use JustinHoltWeb\SpareChange\Elements\Queries\DonationQuery;
use JustinHoltWeb\SpareChange\Enums\DonationStatus;
use JustinHoltWeb\SpareChange\Enums\Frequency;
use JustinHoltWeb\SpareChange\Enums\TributeType;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Models\DonationForm;
use JustinHoltWeb\SpareChange\Models\Fund;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Database\Tables;

use function CraftCms\Cms\t;

/**
 * A donation: one row of the ledger.
 *
 * **The element save never writes payment state.** Status, amounts, gateway references and the
 * receipt number are written once when the row is created and afterwards only by
 * {@see \JustinHoltWeb\SpareChange\Services\Ledger}, with conditional updates. An element save that
 * wrote them would race the webhook: a CP request that loaded the donation while it was pending
 * could put it back to pending after Stripe had marked it paid.
 *
 * The status column is `paymentStatus`, not `status` — `Element::getStatus()` and the element
 * query's `status` param already own that name.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Donation extends Element
{
    // Constants
    // =========================================================================

    /** Columns the element save may write on an existing row. Everything else is the ledger's. */
    public const PROFILE_COLUMNS = ['firstName', 'lastName', 'email', 'phone', 'address', 'isAnonymous', 'comment', 'needsReview', 'reviewNote'];

    // Properties
    // =========================================================================

    public ?string $reference = null;
    public string $paymentStatus = 'pending';
    public string $gateway = '';
    public bool $testMode = false;
    public ?int $donorId = null;
    /** The Craft user signed in when the gift was made, if any. */
    public ?int $userId = null;
    public ?int $campaignId = null;
    public ?int $subscriptionId = null;
    public ?string $formUid = null;
    public ?string $fundUid = null;
    public string $frequency = 'once';
    public bool $isRenewal = false;
    public string $currency = 'USD';
    public int $amount = 0;
    public int $feeAmount = 0;
    public int $totalAmount = 0;
    public int $refundedAmount = 0;
    public string $baseCurrency = 'USD';
    public int $baseAmount = 0;
    public string $exchangeRate = '1';
    public ?string $paymentRef = null;
    public ?string $transactionRef = null;
    public ?string $receiptNumber = null;
    public ?DateTime $receiptIssuedAt = null;
    public ?DateTime $paidAt = null;
    public ?DateTime $refundedAt = null;
    public ?string $firstName = null;
    public ?string $lastName = null;
    public ?string $email = null;
    public ?string $phone = null;
    public bool $isAnonymous = false;
    public ?string $comment = null;
    public ?string $tributeType = null;
    public ?string $tributeName = null;
    public ?string $tributeRecipientName = null;
    public ?string $tributeRecipientEmail = null;
    public ?string $tributeMessage = null;
    public ?DateTime $tributeSentAt = null;
    public bool $giftAid = false;
    public ?int $commerceOrderId = null;
    public ?int $commerceLineItemId = null;
    public ?string $ipHash = null;
    public bool $needsReview = false;
    public ?string $reviewNote = null;
    public ?DateTime $anonymizedAt = null;

    /** @var array<string,string> */
    private array $_address = [];

    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return t('Donation', category: 'spare-change');
    }

    public static function lowerDisplayName(): string
    {
        return t('donation', category: 'spare-change');
    }

    public static function pluralDisplayName(): string
    {
        return t('Donations', category: 'spare-change');
    }

    public static function pluralLowerDisplayName(): string
    {
        return t('donations', category: 'spare-change');
    }

    public static function refHandle(): ?string
    {
        return 'donation';
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function isLocalized(): bool
    {
        return false;
    }

    public static function statuses(): array
    {
        $statuses = [];

        foreach (DonationStatus::cases() as $case) {
            $statuses[$case->value] = ['label' => $case->label(), 'color' => $case->color()];
        }

        return $statuses;
    }

    /**
     * @return DonationQuery
     */
    public static function find(): DonationQuery
    {
        return new DonationQuery(static::class);
    }

    protected static function defineSources(string $context): array
    {
        $sources = [
            ['key' => '*', 'label' => t('All donations', category: 'spare-change'), 'criteria' => ['testMode' => false], 'defaultSort' => ['dateCreated', 'desc']],
            ['key' => 'paid', 'label' => t('Paid', category: 'spare-change'), 'criteria' => ['testMode' => false, 'paymentStatus' => DonationStatus::countingValues()]],
            ['key' => 'pending', 'label' => t('Pending', category: 'spare-change'), 'criteria' => ['testMode' => false, 'paymentStatus' => ['pending', 'processing']]],
            ['key' => 'review', 'label' => t('Needs review', category: 'spare-change'), 'criteria' => ['needsReview' => true]],
            ['key' => 'refunded', 'label' => t('Refunded', category: 'spare-change'), 'criteria' => ['testMode' => false, 'paymentStatus' => ['refunded', 'partiallyRefunded']]],
        ];

        if (Plugin::getInstance()?->isPro()) {
            $sources[] = ['key' => 'recurring', 'label' => t('Recurring', category: 'spare-change'), 'criteria' => ['testMode' => false, 'recurring' => true]];
        }

        $sources[] = ['key' => 'test', 'label' => t('Test donations', category: 'spare-change'), 'criteria' => ['testMode' => true]];

        return $sources;
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'reference' => ['label' => t('Reference', category: 'spare-change')],
            'amount' => ['label' => t('Amount', category: 'spare-change')],
            'donor' => ['label' => t('Donor', category: 'spare-change')],
            'campaign' => ['label' => t('Campaign', category: 'spare-change')],
            'fund' => ['label' => t('Fund', category: 'spare-change')],
            'gateway' => ['label' => t('Gateway', category: 'spare-change')],
            'frequency' => ['label' => t('Frequency', category: 'spare-change')],
            'receiptNumber' => ['label' => t('Receipt', category: 'spare-change')],
            'paidAt' => ['label' => t('Paid', category: 'spare-change')],
            'dateCreated' => ['label' => t('Date Created')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['amount', 'donor', 'campaign', 'gateway', 'receiptNumber', 'dateCreated'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            ['label' => t('Amount', category: 'spare-change'), 'orderBy' => 'sparechange_donations.baseAmount', 'attribute' => 'amount'],
            ['label' => t('Paid', category: 'spare-change'), 'orderBy' => 'sparechange_donations.paidAt', 'attribute' => 'paidAt'],
            ['label' => t('Receipt', category: 'spare-change'), 'orderBy' => 'sparechange_donations.receiptNumber', 'attribute' => 'receiptNumber'],
            'dateCreated' => t('Date Created'),
        ];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['reference', 'email', 'firstName', 'lastName', 'receiptNumber', 'transactionRef', 'paymentRef'];
    }

    // Public Methods
    // =========================================================================

    public function getStatus(): ?string
    {
        return $this->paymentStatus;
    }

    public function getPaymentStatus(): DonationStatus
    {
        return DonationStatus::tryFrom($this->paymentStatus) ?? DonationStatus::Pending;
    }

    public function getStatusLabel(): string
    {
        return $this->getPaymentStatus()->label();
    }

    public function getStatusColor(): string
    {
        return $this->getPaymentStatus()->color();
    }

    public function getIsPaid(): bool
    {
        return $this->getPaymentStatus()->counts();
    }

    public function getFrequency(): Frequency
    {
        return Frequency::tryFrom($this->frequency) ?? Frequency::Once;
    }

    public function getFrequencyLabel(): string
    {
        return $this->getFrequency()->label();
    }

    /** The gift (excluding covered fees), formatted. */
    public function getAmountFormatted(): string
    {
        return Money::format($this->amount, $this->currency);
    }

    public function getFeeFormatted(): string
    {
        return Money::format($this->feeAmount, $this->currency);
    }

    /** What the donor was charged. */
    public function getTotalFormatted(): string
    {
        return Money::format($this->totalAmount, $this->currency);
    }

    public function getRefundedFormatted(): string
    {
        return Money::format($this->refundedAmount, $this->currency);
    }

    /** What the charity keeps of the charge after refunds. */
    public function getNetAmount(): int
    {
        return max(0, $this->totalAmount - $this->refundedAmount);
    }

    public function getDonorName(): string
    {
        if ($this->anonymizedAt !== null) {
            return t('Anonymized donor', category: 'spare-change');
        }

        $name = trim(($this->firstName ?? '') . ' ' . ($this->lastName ?? ''));

        return $name !== '' ? $name : (string)$this->email;
    }

    /** The name a public donor wall may show. */
    public function getPublicName(): string
    {
        if ($this->isAnonymous || $this->anonymizedAt !== null) {
            return t('Anonymous', category: 'spare-change');
        }

        return trim(($this->firstName ?? '') . ' ' . mb_substr((string)$this->lastName, 0, 1) . ((string)$this->lastName !== '' ? '.' : ''));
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

    public function getDonor(): ?Donor
    {
        return $this->donorId !== null ? Donor::find()->id($this->donorId)->one() : null;
    }

    public function getCampaign(): ?Campaign
    {
        return $this->campaignId !== null ? Campaign::find()->id($this->campaignId)->status(null)->one() : null;
    }

    public function getForm(): ?DonationForm
    {
        return $this->formUid !== null ? Plugin::getInstance()->forms->getFormByUid($this->formUid) : null;
    }

    public function getFund(): ?Fund
    {
        return $this->fundUid !== null ? Plugin::getInstance()->funds->getFundByUid($this->fundUid) : null;
    }

    public function getFundName(): string
    {
        if ($this->fundUid === null) {
            return '';
        }

        return $this->getFund()->name ?? t('Deleted fund', category: 'spare-change');
    }

    public function getTributeLabel(): string
    {
        $type = $this->tributeType !== null ? TributeType::tryFrom($this->tributeType) : null;

        return $type !== null && $this->tributeName ? $type->label() . ' ' . $this->tributeName : '';
    }

    public function getGatewayName(): string
    {
        return Plugin::getInstance()->gateways->getGatewayByHandle($this->gateway)?->getName() ?? $this->gateway;
    }

    /**
     * The donor-facing receipt / thank-you URL, signed so it can be shared by email without an
     * account and cannot be enumerated.
     */
    public function getReceiptUrl(): ?string
    {
        if ($this->reference === null) {
            return null;
        }

        return Plugin::getInstance()->receipts->receiptUrl($this);
    }

    public function getPostEditUrl(): ?string
    {
        return UrlHelper::cpUrl('spare-change/donations');
    }

    // Authorization
    // -------------------------------------------------------------------------

    public function canView(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_VIEW_DONATIONS);
    }

    public function canSave(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE_DONATIONS);
    }

    public function canDelete(User $user): bool
    {
        // A ledger row is never deleted from the CP: a paid one is a financial record, and an
        // unpaid one is closed by the ledger. Test donations are the exception.
        return $this->testMode && $user->can(Plugin::PERMISSION_MANAGE_DONATIONS);
    }

    public function canDuplicate(User $user): bool
    {
        return false;
    }

    // Events
    // -------------------------------------------------------------------------

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $now = Db::prepareDateForDb(new DateTime());
            $exists = (new \craft\db\Query())->from(Table::DONATIONS)->where(['id' => $this->id])->exists();

            if (!$exists) {
                Db::insert(Table::DONATIONS, $this->ledgerColumns() + $this->profileColumns() + [
                    'id' => $this->id,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                ]);
            } else {
                Db::update(Table::DONATIONS, $this->profileColumns() + ['dateUpdated' => $now], ['id' => $this->id]);
            }
        }

        parent::afterSave($isNew);
    }

    /** @return array<string,mixed> */
    public function profileColumns(): array
    {
        return [
            'firstName' => $this->firstName,
            'lastName' => $this->lastName,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->_address !== [] ? Json::encode($this->_address) : null,
            'isAnonymous' => $this->isAnonymous,
            'comment' => $this->comment,
            'needsReview' => $this->needsReview,
            'reviewNote' => $this->reviewNote,
        ];
    }

    /**
     * Written on insert only.
     *
     * @return array<string,mixed>
     */
    public function ledgerColumns(): array
    {
        return [
            'reference' => $this->reference,
            'paymentStatus' => $this->paymentStatus,
            'gateway' => $this->gateway,
            'testMode' => $this->testMode,
            'donorId' => $this->donorId,
            'userId' => $this->userId,
            'campaignId' => $this->campaignId,
            'subscriptionId' => $this->subscriptionId,
            'formUid' => $this->formUid,
            'fundUid' => $this->fundUid,
            'frequency' => $this->frequency,
            'isRenewal' => $this->isRenewal,
            'currency' => strtoupper($this->currency),
            'amount' => $this->amount,
            'feeAmount' => $this->feeAmount,
            'totalAmount' => $this->totalAmount,
            'refundedAmount' => $this->refundedAmount,
            'baseCurrency' => strtoupper($this->baseCurrency),
            'baseAmount' => $this->baseAmount,
            'exchangeRate' => $this->exchangeRate,
            'paymentRef' => $this->paymentRef,
            'transactionRef' => $this->transactionRef,
            'receiptNumber' => $this->receiptNumber,
            'receiptIssuedAt' => Db::prepareDateForDb($this->receiptIssuedAt),
            'paidAt' => Db::prepareDateForDb($this->paidAt),
            'tributeType' => $this->tributeType,
            'tributeName' => $this->tributeName,
            'tributeRecipientName' => $this->tributeRecipientName,
            'tributeRecipientEmail' => $this->tributeRecipientEmail,
            'tributeMessage' => $this->tributeMessage,
            'giftAid' => $this->giftAid,
            'commerceOrderId' => $this->commerceOrderId,
            'commerceLineItemId' => $this->commerceLineItemId,
            'ipHash' => $this->ipHash,
        ];
    }

    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['reference', 'gateway', 'currency'], 'required'];
        $rules[] = [['currency', 'baseCurrency'], 'match', 'pattern' => '/^[A-Z]{3}$/'];
        $rules[] = [['amount', 'feeAmount', 'totalAmount', 'refundedAmount', 'baseAmount'], 'integer', 'min' => 0];
        $rules[] = [['paymentStatus'], 'in', 'range' => array_map(static fn(DonationStatus $s) => $s->value, DonationStatus::cases())];
        $rules[] = [['email', 'tributeRecipientEmail'], 'email', 'skipOnEmpty' => true];
        $rules[] = [['firstName', 'lastName', 'email', 'tributeName', 'tributeRecipientName'], 'string', 'max' => 255];
        $rules[] = [['comment', 'tributeMessage'], 'string', 'max' => 2000];

        return $rules;
    }

    protected function uiLabel(): ?string
    {
        return $this->getTotalFormatted() . ' · ' . $this->getDonorName();
    }

    protected function cpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('spare-change/donations/' . $this->id);
    }

    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'reference' => Html::tag('code', Html::encode((string)$this->reference)),
            'amount' => Html::encode($this->getTotalFormatted()) . ($this->testMode ? ' ' . Html::tag('span', t('Test', category: 'spare-change'), ['class' => 'sc-test-badge']) : ''),
            'donor' => Html::encode($this->getDonorName()),
            'campaign' => ($c = $this->getCampaign()) !== null ? Html::encode((string)$c->title) : '',
            'fund' => Html::encode($this->getFundName()),
            'gateway' => Html::encode($this->getGatewayName()),
            'frequency' => Html::encode($this->getFrequencyLabel()) . ($this->isRenewal ? ' ' . t('(renewal)', category: 'spare-change') : ''),
            'receiptNumber' => Html::encode((string)$this->receiptNumber),
            default => parent::attributeHtml($attribute),
        };
    }

    protected function statusFieldHtml(): string
    {
        return Cp::statusLabelHtml(['color' => $this->getStatusColor(), 'label' => $this->getStatusLabel()]);
    }
}
