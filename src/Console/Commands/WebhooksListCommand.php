<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\SpareChange\Plugin;

/** Lists recent webhook deliveries. */
class WebhooksListCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'spare-change:webhooks:list
        {limit=30 : How many}
        {--status= : Only rows with this status (received, processed, ignored, failed)}';

    #[\Override]
    protected $description = 'Lists recent webhook deliveries.';

    #[\Override]
    protected $aliases = ['spare-change/webhooks/list'];

    public function handle(): int
    {
        $status = $this->option('status');
        $rows = Plugin::getInstance()->webhooks->recent(max(1, (int) $this->argument('limit')), is_string($status) && $status !== '' ? $status : null);

        if ($rows === []) {
            $this->line('No webhook deliveries.');

            return self::SUCCESS;
        }

        $this->table(['ID', 'Gateway', 'Type', 'Mode', 'Status', 'Tries', 'Received', 'Note'], array_map(static fn (array $r) => [
            $r['id'], $r['gateway'], $r['eventType'], $r['testMode'] ? 'test' : 'live', $r['status'], $r['attempts'], $r['dateReceived'], mb_substr((string) $r['error'], 0, 60),
        ], $rows));

        return self::SUCCESS;
    }
}
