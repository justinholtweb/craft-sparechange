<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use DateTime;
use Illuminate\Console\Command;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Plugin;
use Throwable;

/**
 * Asks the gateways about pending donations, for webhooks that never arrived. Every answer is an
 * authenticated API response, applied through the same ledger as a webhook.
 */
class DonationsReconcileCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'spare-change:donations:reconcile
        {--hours=72 : Only donations created in the last N hours}
        {--reference= : Only this donation reference}';

    #[\Override]
    protected $description = 'Asks the gateways about pending donations whose webhook never came.';

    /** The Spare Change 5 command. */
    #[\Override]
    protected $aliases = ['spare-change/donations/reconcile'];

    public function handle(): int
    {
        $plugin = Plugin::getInstance();
        $query = Donation::find()->paymentStatus(['pending', 'processing']);
        $reference = $this->option('reference');

        if (is_string($reference) && $reference !== '') {
            $query->reference($reference);
        } else {
            $hours = max(1, (int) $this->option('hours'));
            $query->dateCreated('>= '.new DateTime()->modify("-$hours hours")->format(DateTime::ATOM));
        }

        $checked = 0;

        foreach ($query->all() as $donation) {
            $gateway = $plugin->gateways->getGatewayByHandle($donation->gateway);

            if ($gateway === null || $gateway->isOffline()) {
                continue;
            }

            $checked++;

            try {
                foreach ($gateway->fetchPayment($donation) as $event) {
                    $this->line("{$donation->reference}: {$event->type->value} → ".$plugin->ledger->apply($event));
                }
            } catch (Throwable $e) {
                $this->error("{$donation->reference}: {$e->getMessage()}");
            }
        }

        $this->info("$checked checked.");

        return self::SUCCESS;
    }
}
