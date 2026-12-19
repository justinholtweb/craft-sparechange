<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use craft\base\Component;
use craft\elements\User;
use craft\helpers\Db;
use DateTime;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Enums\DonationStatus;
use JustinHoltWeb\SpareChange\Enums\EventType;
use JustinHoltWeb\SpareChange\Enums\SubscriptionStatus;
use JustinHoltWeb\SpareChange\Events\DonationEvent;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;
use JustinHoltWeb\SpareChange\Models\Subscription;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Database\Tables;
use yii\db\IntegrityException;

use function CraftCms\Cms\t;

/**
 * The only code that changes where a donation's money is.
 *
 * Gateways translate what they can prove into {@see GatewayEvent}s; this applies them. Every
 * transition is a conditional `UPDATE` (… `WHERE paymentStatus IN (…)`), so of two requests
 * reporting the same payment exactly one changes the row, and only that one draws a receipt
 * number, recomputes totals and sends the email. Renewals are *inserted* under the gateway's
 * transaction id, which is unique per gateway, so a renewal can be recorded once at most however
 * many routes report it.
 *
 * Every call returns an outcome (`applied`, `duplicate`, `ignored`, `review`) for the webhook log.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Ledger extends Component
{
    // Constants
    // =========================================================================

    public const OUTCOME_APPLIED = 'applied';
    public const OUTCOME_DUPLICATE = 'duplicate';
    public const OUTCOME_IGNORED = 'ignored';
    public const OUTCOME_REVIEW = 'review';

    /** @event DonationEvent After a donation is marked paid (first payments and renewals). */
    public const EVENT_AFTER_PAY = 'afterPay';
    /** @event DonationEvent After a refund is recorded. */
    public const EVENT_AFTER_REFUND = 'afterRefund';
    /** @event DonationEvent After a payment fails. */
    public const EVENT_AFTER_FAIL = 'afterFail';

    // Public Methods
    // =========================================================================

    /**
     * Applies one proven fact.
     */
    public function apply(GatewayEvent $event): string
    {
        return match ($event->type) {
            EventType::PaymentSucceeded => $this->onPaymentSucceeded($event),
            EventType::PaymentProcessing => $this->onPaymentProcessing($event),
            EventType::PaymentFailed => $this->onPaymentFailed($event),
            EventType::Refunded => $this->onRefund($event),
            EventType::DisputeOpened, EventType::DisputeClosed => $this->onDispute($event),
            EventType::SubscriptionPayment => $this->onSubscriptionPayment($event),
            EventType::SubscriptionPaymentFailed => $this->onSubscriptionPaymentFailed($event),
            EventType::SubscriptionStatus => $this->onSubscriptionStatus($event),
            EventType::SubscriptionLinked => $this->onSubscriptionLinked($event),
        };
    }

    /**
     * Staff record that an offline gift arrived. The staff member is the verification; the event
     * row says who.
     */
    public function markReceived(Donation $donation, ?User $user, string $note = ''): string
    {
        $gateway = Plugin::getInstance()->gateways->getGatewayByHandle($donation->gateway);

        if ($gateway === null || !$gateway->isOffline()) {
            return self::OUTCOME_IGNORED;
        }

        $event = GatewayEvent::make(EventType::PaymentSucceeded, $donation->gateway, $donation->testMode, [
            'source' => GatewayEvent::SOURCE_STAFF,
            'donationReference' => $donation->reference,
            'amount' => $donation->totalAmount,
            'currency' => $donation->currency,
            'message' => $note !== '' ? $note : null,
        ]);

        return $this->markPaid($donation, $event, $user);
    }

    /**
     * Refunds through the gateway (or, for offline gifts, records staff's refund) and applies the
     * gateway's answer.
     *
     * @throws \Throwable when the gateway refuses
     */
    public function refund(Donation $donation, ?int $amount, ?User $user): string
    {
        if (!in_array($donation->paymentStatus, DonationStatus::refundableValues(), true)) {
            return self::OUTCOME_IGNORED;
        }

        $remaining = $donation->totalAmount - $donation->refundedAmount;
        $amount = $amount === null ? null : max(1, min($amount, $remaining));
        $gateway = Plugin::getInstance()->gateways->getGatewayByHandle($donation->gateway);

        if ($gateway === null || $donation->gateway === 'commerce') {
            throw new \RuntimeException(t('Refund Commerce donations from the order.', category: 'spare-change'));
        }

        if ($gateway->isOffline()) {
            $event = GatewayEvent::make(EventType::Refunded, $donation->gateway, $donation->testMode, [
                'source' => GatewayEvent::SOURCE_STAFF,
                'donationReference' => $donation->reference,
                'amount' => $donation->refundedAmount + ($amount ?? $remaining),
                'currency' => $donation->currency,
            ]);

            return $this->applyRefund($donation, $event, $user);
        }

        $outcome = self::OUTCOME_IGNORED;

        foreach ($gateway->refund($donation, $amount) as $event) {
            $outcome = $this->applyRefund($donation, $event, $user);
        }

        return $outcome;
    }

    /**
     * Closes pending donations nobody finished, so they stop showing as pending.
     */
    public function abandonStale(int $hours): int
    {
        $cutoff = Db::prepareDateForDb((new DateTime())->modify("-$hours hours"));

        return Db::update(Table::DONATIONS, ['paymentStatus' => DonationStatus::Abandoned->value], [
            'and',
            ['paymentStatus' => DonationStatus::Pending->value],
            ['<', 'dateCreated', $cutoff],
            // An offline pledge is pending by design until staff record the money.
            ['not', ['gateway' => 'offline']],
        ]);
    }

    /**
     * The donation an event is about: by our reference first (carried in metadata), then by the
     * gateway's transaction id, then by its payment id. Always within the event's gateway.
     */
    public function findDonation(GatewayEvent $event): ?Donation
    {
        $query = static fn() => Donation::find()->gateway($event->gateway);

        if ($event->donationReference !== null && $event->donationReference !== '') {
            $donation = $query()->reference($event->donationReference)->one();

            if ($donation !== null) {
                return $donation;
            }
        }

        if ($event->transactionRef !== null && $event->transactionRef !== '') {
            $donation = $query()->transactionRef($event->transactionRef)->one();

            if ($donation !== null) {
                return $donation;
            }
        }

        if ($event->paymentRef !== null && $event->paymentRef !== '') {
            return $query()->paymentRef($event->paymentRef)->one();
        }

        return null;
    }

    /** Appends to a donation's timeline. */
    public function log(int $donationId, string $type, ?string $from, ?string $to, string $source, ?int $webhookId = null, ?int $userId = null, ?int $amount = null, ?string $note = null): void
    {
        Db::insert(Table::DONATION_EVENTS, [
            'donationId' => $donationId,
            'type' => $type,
            'fromStatus' => $from,
            'toStatus' => $to,
            'source' => $source,
            'webhookId' => $webhookId,
            'userId' => $userId,
            'amount' => $amount,
            'note' => $note !== null ? mb_substr($note, 0, 2000) : null,
        ]);
    }

    /**
     * @return array<int,array<string,mixed>> A donation's timeline, oldest first.
     */
    public function getTimeline(int $donationId): array
    {
        return (new \craft\db\Query())
            ->from(Table::DONATION_EVENTS)
            ->where(['donationId' => $donationId])
            ->orderBy(['id' => SORT_ASC])
            ->all();
    }

    // Payment events
    // =========================================================================

    private function onPaymentSucceeded(GatewayEvent $event): string
    {
        $donation = $this->findDonation($event);

        if ($donation === null) {
            return self::OUTCOME_IGNORED;
        }

        return $this->markPaid($donation, $event);
    }

    private function onPaymentProcessing(GatewayEvent $event): string
    {
        $donation = $this->findDonation($event);

        if ($donation === null || !$this->sameMode($donation, $event)) {
            return self::OUTCOME_IGNORED;
        }

        $rows = Db::update(Table::DONATIONS, array_filter([
            'paymentStatus' => DonationStatus::Processing->value,
            'transactionRef' => $donation->transactionRef === null ? $event->transactionRef : null,
        ]), ['id' => $donation->id, 'paymentStatus' => DonationStatus::Pending->value]);

        if ($rows !== 1) {
            return self::OUTCOME_DUPLICATE;
        }

        $this->log($donation->id, $event->type->value, $donation->paymentStatus, DonationStatus::Processing->value, $event->source, $event->webhookId);

        return self::OUTCOME_APPLIED;
    }

    private function onPaymentFailed(GatewayEvent $event): string
    {
        $donation = $this->findDonation($event);

        if ($donation === null || !$this->sameMode($donation, $event)) {
            return self::OUTCOME_IGNORED;
        }

        return $this->markFailed($donation, $event);
    }

    private function onRefund(GatewayEvent $event): string
    {
        $donation = $this->findDonation($event);

        if ($donation === null) {
            return self::OUTCOME_IGNORED;
        }

        return $this->applyRefund($donation, $event);
    }

    private function onDispute(GatewayEvent $event): string
    {
        $donation = $this->findDonation($event);

        if ($donation === null || !$this->sameMode($donation, $event)) {
            return self::OUTCOME_IGNORED;
        }

        if ($event->type === EventType::DisputeOpened) {
            $rows = Db::update(Table::DONATIONS, [
                'paymentStatus' => DonationStatus::Disputed->value,
                'needsReview' => true,
                'reviewNote' => t('The donor’s bank opened a dispute: {reason}', ['reason' => $event->message ?: '—'], category: 'spare-change'),
            ], ['id' => $donation->id, 'paymentStatus' => [DonationStatus::Paid->value, DonationStatus::PartiallyRefunded->value]]);

            if ($rows === 1) {
                $this->log($donation->id, $event->type->value, $donation->paymentStatus, DonationStatus::Disputed->value, $event->source, $event->webhookId, null, $event->amount, $event->message);
            }

            return $rows === 1 ? self::OUTCOME_APPLIED : self::OUTCOME_DUPLICATE;
        }

        if ($donation->paymentStatus !== DonationStatus::Disputed->value) {
            return self::OUTCOME_DUPLICATE;
        }

        if ($event->message === 'won') {
            $to = $donation->refundedAmount > 0 ? DonationStatus::PartiallyRefunded->value : DonationStatus::Paid->value;
            $rows = Db::update(Table::DONATIONS, ['paymentStatus' => $to], ['id' => $donation->id, 'paymentStatus' => DonationStatus::Disputed->value]);
        } else {
            $to = DonationStatus::Refunded->value;
            $rows = Db::update(Table::DONATIONS, [
                'paymentStatus' => $to,
                'refundedAmount' => $donation->totalAmount,
                'refundedAt' => Db::prepareDateForDb(new DateTime()),
            ], ['id' => $donation->id, 'paymentStatus' => DonationStatus::Disputed->value]);
        }

        if ($rows === 1) {
            $this->log($donation->id, $event->type->value, DonationStatus::Disputed->value, $to, $event->source, $event->webhookId, null, null, $event->message);
            $this->recompute($donation);
        }

        return $rows === 1 ? self::OUTCOME_APPLIED : self::OUTCOME_DUPLICATE;
    }

    // Subscription events
    // =========================================================================

    private function onSubscriptionPayment(GatewayEvent $event): string
    {
        $subscription = $this->findSubscription($event);

        if ($subscription === null || $subscription->testMode !== $event->testMode) {
            return self::OUTCOME_IGNORED;
        }

        $this->link($subscription, $event);
        $initial = $subscription->initialDonationId !== null
            ? Donation::find()->id($subscription->initialDonationId)->one()
            : null;

        // The first payment completes the donation the donor created by pressing Give.
        if ($initial !== null
            && $event->isFirstPayment !== false
            && in_array($initial->paymentStatus, DonationStatus::payableValues(), true)
        ) {
            $outcome = $this->markPaid($initial, $event);
            $this->afterSubscriptionPayment($subscription, $event);

            return $outcome;
        }

        if ($event->transactionRef === null || $event->transactionRef === '') {
            return self::OUTCOME_IGNORED;
        }

        if (Donation::find()->gateway($event->gateway)->transactionRef($event->transactionRef)->exists()) {
            return self::OUTCOME_DUPLICATE;
        }

        $renewal = $this->buildRenewal($subscription, $initial, $event);

        try {
            if (!Craft::$app->getElements()->saveElement($renewal, false)) {
                throw new \RuntimeException('Could not save the renewal donation.');
            }
        } catch (IntegrityException) {
            // Inserted by a concurrent delivery of the same payment: the unique index did its job.
            return self::OUTCOME_DUPLICATE;
        }

        $this->log($renewal->id, 'renewal.created', null, DonationStatus::Pending->value, $event->source, $event->webhookId);
        $outcome = $this->markPaid($renewal, $event);
        $this->afterSubscriptionPayment($subscription, $event);

        return $outcome;
    }

    private function onSubscriptionPaymentFailed(GatewayEvent $event): string
    {
        $subscription = $this->findSubscription($event);

        if ($subscription === null || $subscription->testMode !== $event->testMode) {
            return self::OUTCOME_IGNORED;
        }

        $this->link($subscription, $event);

        if ($event->isFirstPayment === true && $subscription->initialDonationId !== null) {
            $initial = Donation::find()->id($subscription->initialDonationId)->one();

            if ($initial !== null) {
                $this->markFailed($initial, $event);
            }
        }

        Plugin::getInstance()->subscriptions->update((int)$subscription->id, [
            'failureCount' => new \yii\db\Expression('[[failureCount]] + 1'),
        ]);

        if ($subscription->status === SubscriptionStatus::Active->value) {
            Plugin::getInstance()->subscriptions->update((int)$subscription->id, ['status' => SubscriptionStatus::PastDue->value]);
        }

        return self::OUTCOME_APPLIED;
    }

    private function onSubscriptionStatus(GatewayEvent $event): string
    {
        $subscription = $this->findSubscription($event);
        $status = $event->subscriptionStatus !== null ? SubscriptionStatus::tryFrom($event->subscriptionStatus) : null;

        if ($subscription === null || $status === null || $subscription->testMode !== $event->testMode) {
            return self::OUTCOME_IGNORED;
        }

        $this->link($subscription, $event);

        // Cancelled and expired are terminal: a late "active" from an out-of-order delivery must
        // not resurrect a gift the donor stopped.
        if ($subscription->getSubscriptionStatus()->isFinal() || $subscription->status === $status->value) {
            return self::OUTCOME_DUPLICATE;
        }

        // A "pending" report can't undo activity we already saw.
        if ($status === SubscriptionStatus::Pending) {
            return self::OUTCOME_DUPLICATE;
        }

        $columns = ['status' => $status->value];

        if ($event->nextPaymentAt !== null) {
            $columns['nextPaymentAt'] = Db::prepareDateForDb($event->nextPaymentAt);
        }

        if ($status->isFinal()) {
            $columns['cancelledAt'] = Db::prepareDateForDb($event->occurredAt ?? new DateTime());
            $columns['nextPaymentAt'] = null;
        }

        if ($status === SubscriptionStatus::Active && $subscription->startedAt === null) {
            $columns['startedAt'] = Db::prepareDateForDb($event->occurredAt ?? new DateTime());
        }

        Plugin::getInstance()->subscriptions->update((int)$subscription->id, $columns);

        return self::OUTCOME_APPLIED;
    }

    private function onSubscriptionLinked(GatewayEvent $event): string
    {
        $subscription = $this->findSubscription($event);

        if ($subscription === null || $subscription->testMode !== $event->testMode) {
            return self::OUTCOME_IGNORED;
        }

        return $this->link($subscription, $event) ? self::OUTCOME_APPLIED : self::OUTCOME_DUPLICATE;
    }

    // Transitions
    // =========================================================================

    /**
     * Pending → paid. The one place a donation becomes money.
     */
    private function markPaid(Donation $donation, GatewayEvent $event, ?User $user = null): string
    {
        if (!$this->sameMode($donation, $event)) {
            return self::OUTCOME_IGNORED;
        }

        if ($event->currency !== null && strtoupper($event->currency) !== $donation->currency
            || $event->amount !== null && $event->amount !== $donation->totalAmount
        ) {
            // A renewal has no amount to disagree with until we insert it; anything else that
            // disagrees is held for a person.
            if (!$donation->isRenewal) {
                $this->flagReview($donation, t('The gateway reported {amount} {currency}, but this donation is for {expected}.', [
                    'amount' => $event->amount ?? '?',
                    'currency' => $event->currency ?? '?',
                    'expected' => $donation->getTotalFormatted(),
                ], category: 'spare-change'), $event);

                return self::OUTCOME_REVIEW;
            }
        }

        if (in_array($donation->paymentStatus, DonationStatus::countingValues(), true) || $donation->paymentStatus === DonationStatus::Refunded->value) {
            if ($event->transactionRef === null || $donation->transactionRef === null || $event->transactionRef === $donation->transactionRef) {
                return self::OUTCOME_DUPLICATE;
            }

            $this->flagReview($donation, t('A second payment ({ref}) was reported for a donation that was already paid.', ['ref' => $event->transactionRef], category: 'spare-change'), $event);

            return self::OUTCOME_REVIEW;
        }

        $paidAt = $event->occurredAt ?? new DateTime();
        $receipts = Plugin::getInstance()->receipts;
        $receipts->ensureCounter($receipts->scopeFor($donation->testMode, $paidAt));

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();

        try {
            $columns = [
                'paymentStatus' => DonationStatus::Paid->value,
                'paidAt' => Db::prepareDateForDb($paidAt),
            ];

            if ($event->transactionRef !== null && $event->transactionRef !== '' && $donation->transactionRef === null) {
                $columns['transactionRef'] = $event->transactionRef;
            }

            if ($event->paymentRef !== null && $event->paymentRef !== '' && $donation->paymentRef === null) {
                $columns['paymentRef'] = $event->paymentRef;
            }

            $rows = Db::update(Table::DONATIONS, $columns, [
                'id' => $donation->id,
                'paymentStatus' => DonationStatus::payableValues(),
            ]);

            if ($rows !== 1) {
                $transaction->rollBack();

                return self::OUTCOME_DUPLICATE;
            }

            $number = $receipts->nextNumber($donation->testMode, $paidAt);
            Db::update(Table::DONATIONS, [
                'receiptNumber' => $number,
                'receiptIssuedAt' => Db::prepareDateForDb(new DateTime()),
            ], ['id' => $donation->id, 'receiptNumber' => null]);

            $this->log($donation->id, $event->type->value, $donation->paymentStatus, DonationStatus::Paid->value, $event->source, $event->webhookId, $user?->id, $event->amount, $event->message);
            $transaction->commit();
        } catch (IntegrityException $e) {
            $transaction->rollBack();
            $this->flagReview($donation, t('The gateway’s transaction {ref} is already recorded on another donation.', ['ref' => (string)$event->transactionRef], category: 'spare-change'), $event);

            return self::OUTCOME_REVIEW;
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        $fromStatus = $donation->paymentStatus;
        $fresh = Donation::find()->id($donation->id)->one() ?? $donation;
        $plugin = Plugin::getInstance();

        $donor = $plugin->donors->attach($fresh);

        if ($donor !== null && $event->customerRef !== null) {
            $key = $fresh->gateway . ':' . ($fresh->testMode ? 'test' : 'live');

            if ($donor->getGatewayRef($key) === null) {
                $donor->setGatewayRef($key, $event->customerRef);
                Craft::$app->getElements()->saveElement($donor, false);
            }
        }

        if ($fresh->subscriptionId !== null && $donor !== null) {
            Db::update(Table::SUBSCRIPTIONS, ['donorId' => $donor->id], ['id' => $fresh->subscriptionId, 'donorId' => null], [], false);
        }

        $this->recompute($fresh);

        // Refresh the search keywords: the receipt number and transaction id are searchable.
        Craft::$app->getSearch()->indexElementAttributes($fresh);

        $plugin->notifications->donationPaid($fresh);

        if ($this->hasEventHandlers(self::EVENT_AFTER_PAY)) {
            $this->trigger(self::EVENT_AFTER_PAY, new DonationEvent([
                'donation' => $fresh,
                'fromStatus' => $fromStatus,
                'gatewayEvent' => $event,
            ]));
        }

        return self::OUTCOME_APPLIED;
    }

    private function markFailed(Donation $donation, GatewayEvent $event): string
    {
        $rows = Db::update(Table::DONATIONS, ['paymentStatus' => DonationStatus::Failed->value], [
            'id' => $donation->id,
            'paymentStatus' => [DonationStatus::Pending->value, DonationStatus::Processing->value],
        ]);

        if ($rows !== 1) {
            return self::OUTCOME_DUPLICATE;
        }

        $this->log($donation->id, EventType::PaymentFailed->value, $donation->paymentStatus, DonationStatus::Failed->value, $event->source, $event->webhookId, null, $event->amount, $event->message);

        if ($this->hasEventHandlers(self::EVENT_AFTER_FAIL)) {
            $this->trigger(self::EVENT_AFTER_FAIL, new DonationEvent(['donation' => $donation, 'fromStatus' => $donation->paymentStatus, 'gatewayEvent' => $event]));
        }

        return self::OUTCOME_APPLIED;
    }

    /**
     * Records a cumulative refund. Monotonic: the stored amount only ever grows, so a redelivered
     * or out-of-order refund event can't over- or under-state it.
     */
    private function applyRefund(Donation $donation, GatewayEvent $event, ?User $user = null): string
    {
        if (!$this->sameMode($donation, $event) || $event->amount === null) {
            return self::OUTCOME_IGNORED;
        }

        if ($event->currency !== null && strtoupper($event->currency) !== $donation->currency) {
            $this->flagReview($donation, t('A refund arrived in {currency}, which is not this donation’s currency.', ['currency' => $event->currency], category: 'spare-change'), $event);

            return self::OUTCOME_REVIEW;
        }

        $refundable = array_merge(DonationStatus::refundableValues(), [DonationStatus::Refunded->value]);

        if (!in_array($donation->paymentStatus, $refundable, true)) {
            return self::OUTCOME_IGNORED;
        }

        $cumulative = min($donation->totalAmount, max(0, $event->amount));

        if ($cumulative <= $donation->refundedAmount) {
            return self::OUTCOME_DUPLICATE;
        }

        $to = $cumulative >= $donation->totalAmount ? DonationStatus::Refunded : DonationStatus::PartiallyRefunded;

        $rows = Db::update(Table::DONATIONS, [
            'refundedAmount' => $cumulative,
            'paymentStatus' => $donation->paymentStatus === DonationStatus::Disputed->value ? DonationStatus::Disputed->value : $to->value,
            'refundedAt' => Db::prepareDateForDb($event->occurredAt ?? new DateTime()),
        ], [
            'and',
            ['id' => $donation->id],
            ['<', 'refundedAmount', $cumulative],
        ]);

        if ($rows !== 1) {
            return self::OUTCOME_DUPLICATE;
        }

        $this->log($donation->id, EventType::Refunded->value, $donation->paymentStatus, $to->value, $event->source, $event->webhookId, $user?->id, $cumulative - $donation->refundedAmount);
        $this->recompute($donation);

        if ($this->hasEventHandlers(self::EVENT_AFTER_REFUND)) {
            $this->trigger(self::EVENT_AFTER_REFUND, new DonationEvent(['donation' => $donation, 'fromStatus' => $donation->paymentStatus, 'gatewayEvent' => $event]));
        }

        return self::OUTCOME_APPLIED;
    }

    // Helpers
    // =========================================================================

    /** A test event may never touch a live donation, nor the reverse. */
    private function sameMode(Donation $donation, GatewayEvent $event): bool
    {
        if ($donation->testMode === $event->testMode) {
            return true;
        }

        Craft::warning("Ignored a {$event->type->value} event for donation {$donation->reference}: test/live mode mismatch.", 'spare-change');

        return false;
    }

    private function flagReview(Donation $donation, string $note, GatewayEvent $event): void
    {
        Db::update(Table::DONATIONS, ['needsReview' => true, 'reviewNote' => mb_substr($note, 0, 2000)], ['id' => $donation->id]);
        $this->log($donation->id, 'review', $donation->paymentStatus, $donation->paymentStatus, $event->source, $event->webhookId, null, $event->amount, $note);
    }

    private function recompute(Donation $donation): void
    {
        $plugin = Plugin::getInstance();

        $donorId = $donation->donorId ?? (int)((new \craft\db\Query())->select(['donorId'])->from(Table::DONATIONS)->where(['id' => $donation->id])->scalar() ?: 0);

        if ($donorId) {
            $plugin->donors->recomputeTotals((int)$donorId);
        }

        if ($donation->campaignId !== null) {
            $plugin->campaigns->recomputeTotals($donation->campaignId);
        }
    }

    private function findSubscription(GatewayEvent $event): ?Subscription
    {
        $subscriptions = Plugin::getInstance()->subscriptions;

        if ($event->subscriptionRef !== null && ($s = $subscriptions->getByGatewayRef($event->gateway, $event->subscriptionRef)) !== null) {
            return $s;
        }

        if ($event->subscriptionReference !== null && ($s = $subscriptions->getByReference($event->subscriptionReference)) !== null) {
            return $s->gateway === $event->gateway ? $s : null;
        }

        if ($event->donationReference !== null) {
            $donation = Donation::find()->gateway($event->gateway)->reference($event->donationReference)->one();

            if ($donation?->subscriptionId !== null) {
                return $subscriptions->getById($donation->subscriptionId);
            }
        }

        return null;
    }

    /**
     * Records the gateway's subscription id against ours, once. A subscription already linked to a
     * different gateway subscription is never relinked.
     */
    private function link(Subscription $subscription, GatewayEvent $event): bool
    {
        if ($event->subscriptionRef === null || $subscription->gatewaySubscriptionRef !== null) {
            return false;
        }

        try {
            $rows = Plugin::getInstance()->subscriptions->update((int)$subscription->id, ['gatewaySubscriptionRef' => $event->subscriptionRef]);
        } catch (IntegrityException) {
            return false;
        }

        $subscription->gatewaySubscriptionRef = $event->subscriptionRef;

        return $rows === 1;
    }

    private function afterSubscriptionPayment(Subscription $subscription, GatewayEvent $event): void
    {
        $renewals = (int)Donation::find()->subscriptionId($subscription->id)->isRenewal()->paid()->count();
        $columns = [
            'renewalCount' => $renewals,
            'lastPaymentAt' => Db::prepareDateForDb($event->occurredAt ?? new DateTime()),
        ];

        if ($event->nextPaymentAt !== null) {
            $columns['nextPaymentAt'] = Db::prepareDateForDb($event->nextPaymentAt);
        }

        $current = Plugin::getInstance()->subscriptions->getById((int)$subscription->id);

        if ($current !== null && !$current->getSubscriptionStatus()->isFinal()) {
            $columns['status'] = SubscriptionStatus::Active->value;
            $columns['startedAt'] = $current->startedAt !== null ? Db::prepareDateForDb($current->startedAt) : $columns['lastPaymentAt'];
        }

        Plugin::getInstance()->subscriptions->update((int)$subscription->id, $columns);
    }

    /**
     * A renewal donation, copied from the subscription and its first gift, carrying the gateway's
     * transaction id so the unique index guards it.
     */
    private function buildRenewal(Subscription $subscription, ?Donation $initial, GatewayEvent $event): Donation
    {
        $settings = Plugin::getInstance()->getSettings();
        $charged = $event->amount ?? $subscription->totalAmount;
        $matches = $charged === $subscription->totalAmount && ($event->currency === null || strtoupper($event->currency) === $subscription->currency);
        $currency = $event->currency !== null ? strtoupper($event->currency) : $subscription->currency;
        $amount = $matches ? $subscription->amount : $charged;
        $rate = $settings->rateFor($currency) ?? '1';

        $renewal = new Donation([
            'reference' => Donations::newReference(),
            'paymentStatus' => DonationStatus::Pending->value,
            'gateway' => $subscription->gateway,
            'testMode' => $subscription->testMode,
            'donorId' => $subscription->donorId,
            'campaignId' => $subscription->campaignId,
            'subscriptionId' => $subscription->id,
            'formUid' => $subscription->formUid,
            'fundUid' => $subscription->fundUid,
            'frequency' => $subscription->frequency,
            'isRenewal' => true,
            'currency' => $currency,
            'amount' => $amount,
            'feeAmount' => $matches ? $subscription->feeAmount : 0,
            'totalAmount' => $charged,
            'baseCurrency' => $settings->getBaseCurrency(),
            'baseAmount' => \JustinHoltWeb\SpareChange\Helpers\Money::convert($amount, $currency, $settings->getBaseCurrency(), $rate),
            'exchangeRate' => $rate,
            'transactionRef' => $event->transactionRef,
            'paymentRef' => $event->paymentRef,
            'firstName' => $initial?->firstName,
            'lastName' => $initial?->lastName,
            'email' => $initial->email ?? $event->email,
            'phone' => $initial?->phone,
            'isAnonymous' => $initial->isAnonymous ?? false,
            'giftAid' => $initial->giftAid ?? false,
            'userId' => $initial?->userId,
            'needsReview' => !$matches,
            'reviewNote' => $matches ? null : t('The gateway charged {amount} for a recurring gift of {expected}.', [
                'amount' => \JustinHoltWeb\SpareChange\Helpers\Money::format($charged, $currency),
                'expected' => $subscription->getTotalFormatted(),
            ], category: 'spare-change'),
        ]);

        if ($initial !== null) {
            $renewal->setAddress($initial->getAddress());
        }

        return $renewal;
    }
}
