<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use DateTime;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Gateways\WebhookVerificationException;
use JustinHoltWeb\SpareChange\Plugin;
use Throwable;

/**
 * The webhook ledger: verify, record once, process once.
 *
 * 1. **Verify before parse.** The gateway proves the raw body; nothing is decoded or stored until
 *    it has. Unconfigured is a 403, a bad signature a 400.
 * 2. **Record once.** `(gateway, eventId)` is a unique key. A redelivery hits it and is answered
 *    200 without doing anything (unless the first attempt failed, in which case it is retried).
 * 3. **Process once.** A row is *claimed* by a conditional update that bumps `attempts` — MySQL
 *    reports a no-op update as zero rows, so the counter is what makes a claim distinguishable —
 *    and only the claimant applies it. A failure leaves the row `failed` and answers 500 so the
 *    gateway retries; `spare-change/webhooks/retry` does the same by hand.
 *
 * Processing is synchronous: applying an event is a few indexed updates, and answering 200 only
 * after the ledger has it means a crash can never be acknowledged as success.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class Webhooks
{
    // Constants
    // =========================================================================

    public const STATUS_RECEIVED = 'received';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_FAILED = 'failed';

    // Public Methods
    // =========================================================================

    /**
     * Handles one delivery.
     *
     * @param  array<string,string>  $headers  Lower-cased names.
     * @return array{status:int,message:string,id:?int}
     */
    public function receive(string $gatewayHandle, string $body, array $headers): array
    {
        $gateway = Plugin::getInstance()->gateways->getGatewayByHandle($gatewayHandle);

        if ($gateway === null || ! $gateway->isEnabled()) {
            return ['status' => 404, 'message' => 'Unknown gateway.', 'id' => null];
        }

        try {
            ['payload' => $payload, 'testMode' => $testMode] = $gateway->verifyWebhook($body, $headers);
        } catch (WebhookVerificationException $e) {
            Log::warning("Refused a {$gatewayHandle} webhook: {$e->getMessage()}");

            return ['status' => $e->httpStatus, 'message' => $e->getMessage(), 'id' => null];
        }

        $eventId = $gateway->getWebhookEventId($payload);

        if ($eventId === null || $eventId === '') {
            return ['status' => 400, 'message' => 'No event id.', 'id' => null];
        }

        $now = Sql::date(new DateTime);

        try {
            $id = Sql::insertGetId(Tables::WEBHOOKS, [
                'gateway' => $gatewayHandle,
                'eventId' => mb_substr($eventId, 0, 255),
                'eventType' => mb_substr($gateway->getWebhookEventType($payload), 0, 128),
                'testMode' => $testMode,
                'status' => self::STATUS_RECEIVED,
                'payload' => $body,
                'dateReceived' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = DB::table(Tables::WEBHOOKS)->where('gateway', $gatewayHandle)->where('eventId', mb_substr($eventId, 0, 255))->first();
            $id = (int) ($existing->id ?? 0);

            if ($existing === null || $existing->status !== self::STATUS_FAILED) {
                return ['status' => 200, 'message' => 'Already received.', 'id' => $id ?: null];
            }
        }

        return $this->process($id);
    }

    /**
     * Claims and applies one recorded delivery.
     *
     * @return array{status:int,message:string,id:?int}
     */
    public function process(int $id): array
    {
        $claimed = Sql::update(Tables::WEBHOOKS, [
            'status' => self::STATUS_PROCESSING,
            // Always changes the row, so a claim is distinguishable on MySQL (no-op updates count 0).
            'attempts' => DB::raw(DB::getQueryGrammar()->wrap('attempts').' + 1'),
        ], ['id' => $id, 'status' => [self::STATUS_RECEIVED, self::STATUS_FAILED]]);

        if ($claimed !== 1) {
            return ['status' => 200, 'message' => 'Already being processed.', 'id' => $id];
        }

        $row = DB::table(Tables::WEBHOOKS)->where('id', $id)->first();
        $gateway = $row !== null ? Plugin::getInstance()->gateways->getGatewayByHandle((string) $row->gateway) : null;
        $payload = $row !== null ? json_decode((string) $row->payload, true) : null;

        if ($gateway === null || ! is_array($payload)) {
            $this->finish($id, self::STATUS_FAILED, 'The gateway or payload is gone.');

            return ['status' => 500, 'message' => 'Unprocessable.', 'id' => $id];
        }

        try {
            $events = $gateway->normalizeWebhook($payload, (bool) $row->testMode);
            $outcomes = [];

            foreach ($events as $event) {
                $event->webhookId = $id;
                $outcomes[] = $event->type->value.': '.Plugin::getInstance()->ledger->apply($event);
            }
        } catch (Throwable $e) {
            Log::error("Spare Change webhook {$id} failed: {$e->getMessage()}", ['exception' => $e]);
            $this->finish($id, self::STATUS_FAILED, $e->getMessage());

            return ['status' => 500, 'message' => 'Processing failed; it will be retried.', 'id' => $id];
        }

        $this->finish($id, $outcomes === [] ? self::STATUS_IGNORED : self::STATUS_PROCESSED, $outcomes === [] ? null : implode('; ', $outcomes));

        return ['status' => 200, 'message' => $outcomes === [] ? 'Ignored.' : 'OK', 'id' => $id];
    }

    /**
     * Retries failed deliveries, and ones stuck in `processing` for over ten minutes (a crashed
     * worker).
     *
     * @return int how many succeeded
     */
    public function retry(?int $id = null): int
    {
        $stale = Sql::date((new DateTime)->modify('-10 minutes'));

        Sql::update(Tables::WEBHOOKS, ['status' => self::STATUS_FAILED], static fn (Builder $q) => $q
            ->where('status', self::STATUS_PROCESSING)
            ->where('dateUpdated', '<', $stale));

        $ids = DB::table(Tables::WEBHOOKS)
            ->where('status', self::STATUS_FAILED)
            ->when($id !== null, static fn (Builder $q) => $q->where('id', $id))
            ->orderBy('id')
            ->pluck('id');

        $ok = 0;

        foreach ($ids as $rowId) {
            if ($this->process((int) $rowId)['status'] === 200) {
                $ok++;
            }
        }

        return $ok;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function recent(int $limit = 50, ?string $status = null): array
    {
        return DB::table(Tables::WEBHOOKS)
            ->select(['id', 'gateway', 'eventId', 'eventType', 'testMode', 'status', 'attempts', 'error', 'dateReceived', 'dateProcessed'])
            ->when($status !== null, static fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(static fn (object $row) => (array) $row)
            ->all();
    }

    /**
     * Drops old payloads (they hold donor emails); the rows stay as the idempotency record.
     */
    public function prune(int $days): int
    {
        $cutoff = Sql::date(new DateTime()->modify("-$days days"));

        return Sql::update(Tables::WEBHOOKS, ['payload' => null], static fn (Builder $q) => $q
            ->whereIn('status', [self::STATUS_PROCESSED, self::STATUS_IGNORED])
            ->where('dateReceived', '<', $cutoff)
            ->whereNotNull('payload'));
    }

    // Private Methods
    // =========================================================================

    private function finish(int $id, string $status, ?string $note): void
    {
        Sql::update(Tables::WEBHOOKS, [
            'status' => $status,
            'error' => $note !== null ? mb_substr($note, 0, 2000) : null,
            'dateProcessed' => Sql::date(new DateTime),
        ], ['id' => $id]);
    }
}
