<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\models;

use Craft;
use craft\base\Model;
use DateTime;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\elements\Donor;
use justinholtweb\sparechange\enums\Frequency;
use justinholtweb\sparechange\enums\SubscriptionStatus;
use justinholtweb\sparechange\helpers\Money;
use justinholtweb\sparechange\Plugin;

/**
 * A recurring gift (Pro), mirrored from the gateway's subscription.
 *
 * Spare Change never charges a card itself: the gateway owns the schedule, retries and dunning,
 * and every payment and status change arrives here as a webhook.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Subscription extends Model
{
    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?string $uid = null;
    public string $reference = '';
    public string $gateway = '';
    public ?string $gatewaySubscriptionRef = null;
    public string $status = 'pending';
    public bool $testMode = false;
    public ?int $donorId = null;
    public ?int $campaignId = null;
    public ?int $initialDonationId = null;
    public ?string $formUid = null;
    public ?string $fundUid = null;
    public string $frequency = 'monthly';
    public string $currency = 'USD';
    public int $amount = 0;
    public int $feeAmount = 0;
    public int $totalAmount = 0;
    public int $renewalCount = 0;
    public int $failureCount = 0;
    public ?DateTime $startedAt = null;
    public ?DateTime $lastPaymentAt = null;
    public ?DateTime $nextPaymentAt = null;
    public ?DateTime $cancelledAt = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;

    // Public Methods
    // =========================================================================

    public function datetimeAttributes(): array
    {
        return ['startedAt', 'lastPaymentAt', 'nextPaymentAt', 'cancelledAt', 'dateCreated', 'dateUpdated'];
    }

    public function getSubscriptionStatus(): SubscriptionStatus
    {
        return SubscriptionStatus::tryFrom($this->status) ?? SubscriptionStatus::Pending;
    }

    public function getStatusLabel(): string
    {
        return $this->getSubscriptionStatus()->label();
    }

    public function getStatusColor(): string
    {
        return $this->getSubscriptionStatus()->color();
    }

    public function getFrequency(): Frequency
    {
        return Frequency::tryFrom($this->frequency) ?? Frequency::Monthly;
    }

    public function getFrequencyLabel(): string
    {
        return $this->getFrequency()->label();
    }

    public function getTotalFormatted(): string
    {
        return Money::format($this->totalAmount, $this->currency);
    }

    /** "$25.00 monthly" */
    public function getSummary(): string
    {
        return Craft::t('spare-change', '{amount} {frequency}', [
            'amount' => $this->getTotalFormatted(),
            'frequency' => mb_strtolower($this->getFrequencyLabel()),
        ]);
    }

    public function getIsLive(): bool
    {
        return $this->getSubscriptionStatus()->isLive();
    }

    public function getDonor(): ?Donor
    {
        return $this->donorId !== null ? Donor::find()->id($this->donorId)->one() : null;
    }

    public function getCampaign(): ?Campaign
    {
        return $this->campaignId !== null ? Campaign::find()->id($this->campaignId)->status(null)->one() : null;
    }

    /**
     * @return Donation[]
     */
    public function getDonations(): array
    {
        return $this->id !== null ? Donation::find()->subscriptionId($this->id)->orderBy(['elements.dateCreated' => SORT_DESC])->all() : [];
    }

    public function getGatewayName(): string
    {
        return Plugin::getInstance()->gateways->getGatewayByHandle($this->gateway)?->getName() ?? $this->gateway;
    }
}
