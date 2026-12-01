<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\sparechange\Plugin;
use yii\console\ExitCode;

/**
 * The webhook log from the command line.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class WebhooksController extends Controller
{
    /** @var string|null Only rows with this status (received, processed, ignored, failed). */
    public ?string $status = null;

    /** @var int|null Retry only this row. */
    public ?int $webhook = null;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), match ($actionID) {
            'list' => ['status'],
            'retry' => ['webhook'],
            default => [],
        });
    }

    /** Lists recent deliveries. */
    public function actionList(int $limit = 30): int
    {
        $rows = Plugin::getInstance()->webhooks->recent($limit, $this->status);

        if ($rows === []) {
            $this->stdout("No webhook deliveries.\n");

            return ExitCode::OK;
        }

        $this->table(['ID', 'Gateway', 'Type', 'Mode', 'Status', 'Tries', 'Received', 'Note'], array_map(static fn(array $r) => [
            $r['id'], $r['gateway'], $r['eventType'], $r['testMode'] ? 'test' : 'live', $r['status'], $r['attempts'], $r['dateReceived'], mb_substr((string)$r['error'], 0, 60),
        ], $rows));

        return ExitCode::OK;
    }

    /** Re-processes failed deliveries (and ones stuck mid-processing). */
    public function actionRetry(): int
    {
        $ok = Plugin::getInstance()->webhooks->retry($this->webhook);
        $this->stdout("$ok processed.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}
