<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\sparechange\Plugin;
use yii\console\ExitCode;

/**
 * Annual giving statements (Pro).
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class StatementsController extends Controller
{
    /** @var bool Count who would be emailed without sending anything. */
    public bool $dryRun = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), $actionID === 'send' ? ['dryRun'] : []);
    }

    /** Emails every donor with gifts in `<year>` (default: last year) their statement link. */
    public function actionSend(?int $year = null): int
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->allows('statements')) {
            $this->stderr("Annual statements need Spare Change Pro.\n", Console::FG_RED);

            return ExitCode::CONFIG;
        }

        $year ??= (int)date('Y') - 1;

        if (!$this->dryRun && $this->interactive && !$this->confirm("Email {$year} statements to every donor who gave that year?")) {
            return ExitCode::OK;
        }

        $count = $plugin->statements->sendAll($year, $this->dryRun);
        $this->stdout(($this->dryRun ? "Would email $count donors.\n" : "Queued statements for $count donors.\n"), Console::FG_GREEN);

        return ExitCode::OK;
    }
}
