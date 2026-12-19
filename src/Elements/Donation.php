<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements;

use CraftCms\Cms\Cp\Html\StatusHtml;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Queries\DonationQuery;
use JustinHoltWeb\SpareChange\Elements\Validation\DonationRules;
use JustinHoltWeb\SpareChange\Enums\DonationStatus;
use JustinHoltWeb\SpareChange\Enums\Frequency;
use JustinHoltWeb\SpareChange\Enums\TributeType;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Models\DonationForm;
use JustinHoltWeb\SpareChange\Models\Fund;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Services\Ledger;
use Override;
use Stringable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * A donation: one row of the ledger.
 *
 * **The element save never writes payment state.** Status, amounts, gateway references and the
 * receipt number are written once when the row is created and afterwards only by
 * {@see Ledger}, with conditional updates. An element save that
 * wrote them would race the webhook: a CP request that loaded the donation while it was pending
 * could put it back to pending after Stripe had marked it paid.
 *
 * The status column is `paymentStatus`, not `status`: the element's own status and the query's
 * `status` param already own that name.
 */
#[Ruleset(DonationRules::class)] // @phpstan-ignore argument.type
class Donation extends Element
{
    /** Columns the element save may write on an existing row. Everything else is the ledger's. */
    public const PROFILE_COLUMNS = ['firstName', 'lastName', 'email', 'phone', 'address', 'isAnonymous', 'comment', 'needsReview', 'reviewNote'];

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

    /** From 5.x's Commerce mode. */
    public ?int $commerceOrderId = null;

    public ?int $commerceLineItemId = null;

    public ?string $ipHash = null;

    public bool $needsReview = false;

    public ?string $reviewNote = null;

    public ?DateTime $anonymizedAt = null;

    /** @var array<string,string> */
    private array $address = [];

    #[Override]
    public static function displayName(): string
    {
        return t('Donation', category: 'spare-change');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('donation', category: 'spare-change');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Donations', category: 'spare-change');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('donations', category: 'spare-change');
    }

    #[Override]
    public static function refHandle(): ?string
    {
        return 'donation';
    }

    #[Override]
    public static function hasStatuses(): bool
    {
        return true;
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return false;
    }

    /** @return array<string, array{label: string, color: string}> */
    #[Override]
    public static function statuses(): array
    {
        $statuses = [];

        foreach (DonationStatus::cases() as $case) {
            $statuses[$case->value] = ['label' => $case->label(), 'color' => $case->color()];
        }

        return $statuses;
    }

    #[Override]
    public static function find(): DonationQuery
    {
        return new DonationQuery;
    }

    /** @return array<int, mixed> */
    #[Override]
    protected static function defineSources(string $context): array
    {
        $sources = [
            ['key' => '*', 'label' => t('All donations', category: 'spare-change'), 'criteria' => ['testMode' => false], 'defaultSort' => ['dateCreated', 'desc']],
            ['key' => 'paid', 'label' => t('Paid', category: 'spare-change'), 'criteria' => ['testMode' => false, 'paymentStatus' => DonationStatus::countingValues()]],
            ['key' => 'pending', 'label' => t('Pending', category: 'spare-change'), 'criteria' => ['testMode' => false, 'paymentStatus' => ['pending', 'processing']]],
            ['key' => 'review', 'label' => t('Needs review', category: 'spare-change'), 'criteria' => ['needsReview' => true]],
            ['key' => 'refunded', 'label' => t('Refunded', category: 'spare-change'), 'criteria' => ['testMode' => false, 'paymentStatus' => ['refunded', 'partiallyRefunded']]],
        ];

        if (Plugin::getInstance()->isPro()) {
            $sources[] = ['key' => 'recurring', 'label' => t('Recurring', category: 'spare-change'), 'criteria' => ['testMode' => false, 'recurring' => true]];
        }

        $sources[] = ['key' => 'test', 'label' => t('Test donations', category: 'spare-change'), 'criteria' => ['testMode' => true]];

        return $sources;
    }

    /** @return array<string, array{label: string}> */
    #[Override]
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

    /** @return string[] */
    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['amount', 'donor', 'campaign', 'gateway', 'receiptNumber', 'dateCreated'];
    }

    /** @return array<int|string, mixed> */
    #[Override]
    protected static function defineSortOptions(): array
    {
        return [
            ['label' => t('Amount', category: 'spare-change'), 'orderBy' => Tables::DONATIONS.'.baseAmount', 'attribute' => 'amount', 'defaultDir' => 'desc'],
            ['label' => t('Paid', category: 'spare-change'), 'orderBy' => Tables::DONATIONS.'.paidAt', 'attribute' => 'paidAt', 'defaultDir' => 'desc'],
            ['label' => t('Receipt', category: 'spare-change'), 'orderBy' => Tables::DONATIONS.'.receiptNumber', 'attribute' => 'receiptNumber'],
            'dateCreated' => t('Date Created'),
        ];
    }

    /** @return string[] */
    #[Override]
    protected static function defineSearchableAttributes(): array
    {
        return ['reference', 'email', 'firstName', 'lastName', 'receiptNumber', 'transactionRef', 'paymentRef'];
    }

    /** No bulk actions: payment state changes only through the ledger. */
    #[Override]
    protected static function defineActions(string $source): array
    {
        return [];
    }

    #[Override]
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

        $name = trim(($this->firstName ?? '').' '.($this->lastName ?? ''));

        return $name !== '' ? $name : (string) $this->email;
    }

    /** The name a public donor wall may show. */
    public function getPublicName(): string
    {
        if ($this->isAnonymous || $this->anonymizedAt !== null) {
            return t('Anonymous', category: 'spare-change');
        }

        $last = (string) $this->lastName;

        return trim(($this->firstName ?? '').' '.mb_substr($last, 0, 1).($last !== '' ? '.' : ''));
    }

    /** @return array<string,string> */
    public function getAddress(): array
    {
        return $this->address;
    }

    public function setAddress(mixed $value): void
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        $this->address = is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : [];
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

        return $type !== null && $this->tributeName ? $type->label().' '.$this->tributeName : '';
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

    #[Override]
    public function getPostEditUrl(): ?string
    {
        return cp_url('spare-change/donations');
    }

    #[Override]
    public function canView(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_VIEW_DONATIONS);
    }

    #[Override]
    public function canSave(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE_DONATIONS);
    }

    /**
     * A ledger row is never deleted from the CP: a paid one is a financial record, and an unpaid
     * one is closed by the ledger. Test donations are the exception.
     */
    #[Override]
    public function canDelete(User $user): bool
    {
        return $this->testMode && $user->can(Plugin::PERMISSION_MANAGE_DONATIONS);
    }

    #[Override]
    public function canDuplicate(User $user): bool
    {
        return false;
    }

    /**
     * What a request may set on a donation: the donor's contact details and the review flag.
     * Payment state, amounts and references belong to the ledger; Craft 5's `safe` rules kept
     * them out of a post, and Craft 6's editor sets every posted attribute, so this does.
     *
     * @param  array<string, mixed>  $values
     */
    #[Override]
    public function setAttributesFromRequest(array $values): void
    {
        if ($this->anonymizedAt !== null) {
            $values = array_intersect_key($values, array_flip(['needsReview', 'reviewNote']));
        }

        parent::setAttributesFromRequest(array_intersect_key($values, array_flip(self::PROFILE_COLUMNS)));
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        if (! $this->propagating) {
            $now = Query::prepareDateForDb(new DateTime);
            $exists = DB::table(Tables::DONATIONS)->where('id', $this->id)->exists();

            if (! $exists) {
                DB::table(Tables::DONATIONS)->insert($this->ledgerColumns() + $this->profileColumns() + [
                    'id' => $this->id,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                ]);
            } else {
                DB::table(Tables::DONATIONS)
                    ->where('id', $this->id)
                    ->update($this->profileColumns() + ['dateUpdated' => $now]);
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
            'address' => $this->address !== [] ? json_encode($this->address, JSON_THROW_ON_ERROR) : null,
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
            'receiptIssuedAt' => Query::prepareDateForDb($this->receiptIssuedAt),
            'paidAt' => Query::prepareDateForDb($this->paidAt),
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

    #[Override]
    protected function uiLabel(): ?string
    {
        return $this->getTotalFormatted().' · '.$this->getDonorName();
    }

    #[Override]
    protected function cpEditUrl(): ?string
    {
        return cp_url('spare-change/donations/'.$this->id);
    }

    #[Override]
    protected function attributeHtml(string $attribute): string|Stringable
    {
        return match ($attribute) {
            'reference' => new HtmlString('<code>'.e((string) $this->reference).'</code>'),
            'amount' => new HtmlString(e($this->getTotalFormatted()).($this->testMode ? ' <span class="sc-test-badge">'.e(t('Test', category: 'spare-change')).'</span>' : '')),
            'donor' => e($this->getDonorName()),
            'campaign' => e((string) $this->getCampaign()?->title),
            'fund' => e($this->getFundName()),
            'gateway' => e($this->getGatewayName()),
            'frequency' => e($this->getFrequencyLabel().($this->isRenewal ? ' '.t('(renewal)', category: 'spare-change') : '')),
            'receiptNumber' => e((string) $this->receiptNumber),
            default => parent::attributeHtml($attribute),
        };
    }

    #[Override]
    protected function statusFieldHtml(): string|Stringable
    {
        return new HtmlString((string) app(StatusHtml::class)->statusLabelHtml([
            'color' => $this->getStatusColor(),
            'label' => $this->getStatusLabel(),
        ]));
    }
}
