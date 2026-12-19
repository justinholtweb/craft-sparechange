<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\SpareChange\Plugin;

/** Emails every donor who gave in a year their statement link (Pro). */
class StatementsSendCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'spare-change:statements:send
        {year? : The year (default: last year)}
        {--dry-run : Count who would be emailed, without sending}';

    #[\Override]
    protected $description = 'Emails every donor who gave in a year a link to their annual statement.';

    #[\Override]
    protected $aliases = ['spare-change/statements/send'];

    public function handle(): int
    {
        $plugin = Plugin::getInstance();

        if (! $plugin->allows('statements')) {
            $this->error('Annual statements need Spare Change Pro.');

            return self::FAILURE;
        }

        $year = $this->argument('year') !== null ? (int) $this->argument('year') : (int) date('Y') - 1;
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && $this->input->isInteractive() && ! $this->confirm("Email {$year} statements to every donor who gave that year?")) {
            return self::SUCCESS;
        }

        $count = $plugin->statements->sendAll($year, $dryRun);
        $this->info($dryRun ? "Would email $count donors." : "Queued statements for $count donors.");

        return self::SUCCESS;
    }
}
