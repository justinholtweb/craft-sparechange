<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Plugin;

/** Recomputes every donor's and campaign's totals from the ledger. Safe to run any time. */
class DonationsRecomputeCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'spare-change:donations:recompute';

    #[\Override]
    protected $description = 'Recomputes every donor’s and campaign’s totals from the ledger.';

    #[\Override]
    protected $aliases = ['spare-change/donations/recompute'];

    public function handle(): int
    {
        $plugin = Plugin::getInstance();

        foreach (Donor::find()->ids() as $id) {
            $plugin->donors->recomputeTotals((int) $id);
        }

        foreach (Campaign::find()->status(null)->ids() as $id) {
            $plugin->campaigns->recomputeTotals((int) $id);
        }

        $this->info('Totals recomputed.');

        return self::SUCCESS;
    }
}
