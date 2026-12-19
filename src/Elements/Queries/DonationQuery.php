<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements\Queries;

use Closure;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\ElementQuery;
use Illuminate\Database\Query\Builder;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Enums\DonationStatus;
use Override;

/**
 * Donation queries.
 *
 * `status()` filters on the payment status (`paid`, `pending`, …), and `paid()` is shorthand for
 * "counts towards totals": paid, partially refunded or disputed. Donations are always enabled
 * elements, so the query starts with no status filter.
 *
 * @extends ElementQuery<Donation>
 */
class DonationQuery extends ElementQuery
{
    /** Identifiers matched exactly, never as a param: a posted `*` or `,` must not widen a lookup. */
    private const EXACT = ['reference', 'paymentRef', 'transactionRef', 'receiptNumber', 'email'];

    private const PARAMS = ['paymentStatus', 'gateway', 'donorId', 'userId', 'campaignId', 'subscriptionId', 'fundUid', 'formUid', 'frequency', 'commerceOrderId'];

    private const BOOLEANS = ['testMode', 'isRenewal', 'needsReview'];

    /** Every column the element hydrates. */
    public const COLUMNS = [
        'reference', 'paymentStatus', 'gateway', 'testMode', 'donorId', 'userId', 'campaignId',
        'subscriptionId', 'formUid', 'fundUid', 'frequency', 'isRenewal', 'currency', 'amount',
        'feeAmount', 'totalAmount', 'refundedAmount', 'baseCurrency', 'baseAmount', 'exchangeRate',
        'paymentRef', 'transactionRef', 'receiptNumber', 'receiptIssuedAt', 'paidAt', 'refundedAt',
        'firstName', 'lastName', 'email', 'phone', 'address', 'isAnonymous', 'comment',
        'tributeType', 'tributeName', 'tributeRecipientName', 'tributeRecipientEmail',
        'tributeMessage', 'tributeSentAt', 'giftAid', 'commerceOrderId', 'commerceLineItemId',
        'ipHash', 'needsReview', 'reviewNote', 'anonymizedAt',
    ];

    #[Override]
    protected string $table = Tables::DONATIONS;

    public mixed $reference = null;

    public mixed $paymentStatus = null;

    public mixed $gateway = null;

    public mixed $testMode = null;

    public mixed $donorId = null;

    public mixed $userId = null;

    public mixed $campaignId = null;

    public mixed $subscriptionId = null;

    public mixed $fundUid = null;

    public mixed $formUid = null;

    public mixed $frequency = null;

    public mixed $recurring = null;

    public mixed $isRenewal = null;

    public mixed $paymentRef = null;

    public mixed $transactionRef = null;

    public mixed $receiptNumber = null;

    public mixed $needsReview = null;

    public mixed $paidAt = null;

    public mixed $commerceOrderId = null;

    public mixed $email = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        $config['status'] ??= null;

        parent::__construct(Donation::class, $config);

        $this->query->addSelect(array_map(
            static fn (string $column) => Tables::DONATIONS.".$column as $column",
            self::COLUMNS,
        ));

        $this->beforeQuery(static function (self $query): void {
            $t = Tables::DONATIONS;

            foreach (self::EXACT as $exact) {
                if (is_string($query->$exact) && $query->$exact !== '') {
                    $query->where("$t.$exact", $query->$exact);
                }
            }

            foreach (self::PARAMS as $param) {
                if ($query->$param !== null) {
                    $query->whereParam("$t.$param", $query->$param);
                }
            }

            foreach (self::BOOLEANS as $bool) {
                if ($query->$bool !== null) {
                    $query->where("$t.$bool", (bool) $query->$bool);
                }
            }

            if ($query->recurring !== null) {
                $query->recurring
                    ? $query->where("$t.frequency", '!=', 'once')
                    : $query->where("$t.frequency", 'once');
            }

            if ($query->paidAt !== null) {
                $query->whereDateParam("$t.paidAt", $query->paidAt);
            }
        });
    }

    #[ElementQueryParam(ElementQueryParamType::String, 'Narrows the results to the donation with this reference (exact match).')]
    public function reference(mixed $value): static
    {
        $this->reference = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the results by payment status.')]
    public function paymentStatus(mixed $value): static
    {
        $this->paymentStatus = $value;

        return $this;
    }

    /** Donations that count towards totals: paid, partially refunded or disputed. */
    public function paid(bool $value = true): static
    {
        $this->paymentStatus = $value
            ? DonationStatus::countingValues()
            : array_merge(['not'], DonationStatus::countingValues());

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the results by gateway handle.')]
    public function gateway(mixed $value): static
    {
        $this->gateway = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the results to test donations, or live ones.')]
    public function testMode(mixed $value = true): static
    {
        $this->testMode = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the results by donor ID.')]
    public function donorId(mixed $value): static
    {
        $this->donorId = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the results by the ID of the user signed in when the gift was made.')]
    public function userId(mixed $value): static
    {
        $this->userId = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the results by campaign ID.')]
    public function campaignId(mixed $value): static
    {
        $this->campaignId = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the results by recurring gift ID.')]
    public function subscriptionId(mixed $value): static
    {
        $this->subscriptionId = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the results by fund UID.')]
    public function fundUid(mixed $value): static
    {
        $this->fundUid = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the results by donation form UID.')]
    public function formUid(mixed $value): static
    {
        $this->formUid = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the results by frequency (once, weekly, monthly, quarterly, yearly).')]
    public function frequency(mixed $value): static
    {
        $this->frequency = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the results to recurring gifts, or one-time gifts.')]
    public function recurring(mixed $value = true): static
    {
        $this->recurring = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the results to renewals of recurring gifts, or not.')]
    public function isRenewal(mixed $value = true): static
    {
        $this->isRenewal = $value;

        return $this;
    }

    public function paymentRef(mixed $value): static
    {
        $this->paymentRef = $value;

        return $this;
    }

    public function transactionRef(mixed $value): static
    {
        $this->transactionRef = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::String, 'Narrows the results to the donation with this receipt number (exact match).')]
    public function receiptNumber(mixed $value): static
    {
        $this->receiptNumber = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the results to donations flagged for review.')]
    public function needsReview(mixed $value = true): static
    {
        $this->needsReview = $value;

        return $this;
    }

    public function paidAt(mixed $value): static
    {
        $this->paidAt = $value;

        return $this;
    }

    public function commerceOrderId(mixed $value): static
    {
        $this->commerceOrderId = $value;

        return $this;
    }

    public function email(mixed $value): static
    {
        $this->email = $value;

        return $this;
    }

    #[Override]
    protected function statusCondition(string $status): Closure
    {
        if (DonationStatus::tryFrom($status) !== null) {
            return static fn (Builder $q) => $q->where(Tables::DONATIONS.'.paymentStatus', $status);
        }

        return parent::statusCondition($status);
    }
}
