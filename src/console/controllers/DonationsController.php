<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\Plugin;
use yii\console\ExitCode;

/**
 * Ledger maintenance from the command line.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonationsController extends Controller
{
    /** @var int Only donations created in the last N hours. */
    public int $hours = 72;

    /** @var string|null Reconcile only this donation reference. */
    public ?string $reference = null;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), match ($actionID) {
            'reconcile' => ['hours', 'reference'],
            default => [],
        });
    }

    /**
     * Asks the gateways about pending donations — for webhooks that never arrived. Every answer is
     * an authenticated API response, applied through the same ledger as a webhook.
     */
    public function actionReconcile(): int
    {
        $plugin = Plugin::getInstance();
        $query = Donation::find()->paymentStatus(['pending', 'processing']);

        if ($this->reference !== null) {
            $query->reference($this->reference);
        } else {
            $query->dateCreated('>= ' . (new \DateTime())->modify("-{$this->hours} hours")->format(\DateTime::ATOM));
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
                    $this->stdout("{$donation->reference}: {$event->type->value} → " . $plugin->ledger->apply($event) . "\n");
                }
            } catch (\Throwable $e) {
                $this->stderr("{$donation->reference}: {$e->getMessage()}\n", Console::FG_RED);
            }
        }

        $this->stdout("$checked checked.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /** Recomputes every donor's and campaign's totals from the ledger. */
    public function actionRecompute(): int
    {
        $plugin = Plugin::getInstance();

        foreach (\justinholtweb\sparechange\elements\Donor::find()->ids() as $id) {
            $plugin->donors->recomputeTotals((int)$id);
        }

        foreach (\justinholtweb\sparechange\elements\Campaign::find()->status(null)->ids() as $id) {
            $plugin->campaigns->recomputeTotals((int)$id);
        }

        $this->stdout("Totals recomputed.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}
