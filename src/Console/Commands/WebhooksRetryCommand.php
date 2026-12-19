<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\SpareChange\Plugin;

/** Re-processes failed deliveries, and ones stuck mid-processing for over ten minutes. */
class WebhooksRetryCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'spare-change:webhooks:retry {--webhook= : Retry only this row}';

    #[\Override]
    protected $description = 'Re-processes failed webhook deliveries.';

    #[\Override]
    protected $aliases = ['spare-change/webhooks/retry'];

    public function handle(): int
    {
        $id = $this->option('webhook');
        $ok = Plugin::getInstance()->webhooks->retry(is_numeric($id) ? (int) $id : null);
        $this->info("$ok processed.");

        return self::SUCCESS;
    }
}
