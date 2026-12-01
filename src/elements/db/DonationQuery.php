<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\elements\db;

use craft\elements\db\ElementQuery;
use craft\helpers\Db;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\enums\DonationStatus;

/**
 * Donation queries.
 *
 * `status()` filters on the payment status (`paid`, `pending`, …), and `paid()` is shorthand for
 * "counts towards totals" — paid, partially refunded or disputed.
 *
 * @method Donation[]|array all($db = null)
 * @method Donation|array|null one($db = null)
 * @extends ElementQuery<int,Donation>
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonationQuery extends ElementQuery
{
    // Properties
    // =========================================================================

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

    // Public Methods
    // =========================================================================

    public function __construct(string $elementType, array $config = [])
    {
        // Donations are always enabled elements; their "status" is the payment status.
        $config['status'] ??= null;
        parent::__construct($elementType, $config);
    }

    public function reference(mixed $value): static
    {
        $this->reference = $value;

        return $this;
    }

    public function paymentStatus(mixed $value): static
    {
        $this->paymentStatus = $value;

        return $this;
    }

    /** Donations that count towards totals: paid, partially refunded or disputed. */
    public function paid(bool $value = true): static
    {
        $this->paymentStatus = $value ? DonationStatus::countingValues() : array_merge(['not'], DonationStatus::countingValues());

        return $this;
    }

    public function gateway(mixed $value): static
    {
        $this->gateway = $value;

        return $this;
    }

    public function testMode(mixed $value = true): static
    {
        $this->testMode = $value;

        return $this;
    }

    public function donorId(mixed $value): static
    {
        $this->donorId = $value;

        return $this;
    }

    public function userId(mixed $value): static
    {
        $this->userId = $value;

        return $this;
    }

    public function campaignId(mixed $value): static
    {
        $this->campaignId = $value;

        return $this;
    }

    public function subscriptionId(mixed $value): static
    {
        $this->subscriptionId = $value;

        return $this;
    }

    public function fundUid(mixed $value): static
    {
        $this->fundUid = $value;

        return $this;
    }

    public function formUid(mixed $value): static
    {
        $this->formUid = $value;

        return $this;
    }

    public function frequency(mixed $value): static
    {
        $this->frequency = $value;

        return $this;
    }

    public function recurring(mixed $value = true): static
    {
        $this->recurring = $value;

        return $this;
    }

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

    public function receiptNumber(mixed $value): static
    {
        $this->receiptNumber = $value;

        return $this;
    }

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

    // Protected Methods
    // =========================================================================

    protected function beforePrepare(): bool
    {
        $this->joinElementTable('sparechange_donations');

        $this->query->addSelect([
            'sparechange_donations.reference',
            'sparechange_donations.paymentStatus',
            'sparechange_donations.gateway',
            'sparechange_donations.testMode',
            'sparechange_donations.donorId',
            'sparechange_donations.userId',
            'sparechange_donations.campaignId',
            'sparechange_donations.subscriptionId',
            'sparechange_donations.formUid',
            'sparechange_donations.fundUid',
            'sparechange_donations.frequency',
            'sparechange_donations.isRenewal',
            'sparechange_donations.currency',
            'sparechange_donations.amount',
            'sparechange_donations.feeAmount',
            'sparechange_donations.totalAmount',
            'sparechange_donations.refundedAmount',
            'sparechange_donations.baseCurrency',
            'sparechange_donations.baseAmount',
            'sparechange_donations.exchangeRate',
            'sparechange_donations.paymentRef',
            'sparechange_donations.transactionRef',
            'sparechange_donations.receiptNumber',
            'sparechange_donations.receiptIssuedAt',
            'sparechange_donations.paidAt',
            'sparechange_donations.refundedAt',
            'sparechange_donations.firstName',
            'sparechange_donations.lastName',
            'sparechange_donations.email',
            'sparechange_donations.phone',
            'sparechange_donations.address',
            'sparechange_donations.isAnonymous',
            'sparechange_donations.comment',
            'sparechange_donations.tributeType',
            'sparechange_donations.tributeName',
            'sparechange_donations.tributeRecipientName',
            'sparechange_donations.tributeRecipientEmail',
            'sparechange_donations.tributeMessage',
            'sparechange_donations.tributeSentAt',
            'sparechange_donations.giftAid',
            'sparechange_donations.commerceOrderId',
            'sparechange_donations.commerceLineItemId',
            'sparechange_donations.ipHash',
            'sparechange_donations.needsReview',
            'sparechange_donations.reviewNote',
            'sparechange_donations.anonymizedAt',
        ]);

        // Exact-match identifiers: never Db::parseParam, so a reference containing `*` or `,`
        // posted from the front end cannot turn into a wildcard or a list.
        foreach (['reference', 'paymentRef', 'transactionRef', 'receiptNumber'] as $exact) {
            if (is_string($this->$exact) && $this->$exact !== '') {
                $this->subQuery->andWhere(["sparechange_donations.$exact" => $this->$exact]);
            }
        }

        foreach (['paymentStatus', 'gateway', 'donorId', 'userId', 'campaignId', 'subscriptionId', 'fundUid', 'formUid', 'frequency', 'commerceOrderId'] as $param) {
            if ($this->$param !== null) {
                $this->subQuery->andWhere(Db::parseParam("sparechange_donations.$param", $this->$param));
            }
        }

        foreach (['testMode', 'isRenewal', 'needsReview'] as $bool) {
            if ($this->$bool !== null) {
                $this->subQuery->andWhere(Db::parseBooleanParam("sparechange_donations.$bool", (bool)$this->$bool));
            }
        }

        if ($this->recurring !== null) {
            $this->subQuery->andWhere($this->recurring
                ? ['not', ['sparechange_donations.frequency' => 'once']]
                : ['sparechange_donations.frequency' => 'once']);
        }

        if ($this->paidAt !== null) {
            $this->subQuery->andWhere(Db::parseDateParam('sparechange_donations.paidAt', $this->paidAt));
        }

        if (is_string($this->email) && $this->email !== '') {
            $this->subQuery->andWhere(['sparechange_donations.email' => $this->email]);
        }

        return parent::beforePrepare();
    }

    protected function statusCondition(string $status): mixed
    {
        if (DonationStatus::tryFrom($status) !== null) {
            return ['sparechange_donations.paymentStatus' => $status];
        }

        return parent::statusCondition($status);
    }
}
