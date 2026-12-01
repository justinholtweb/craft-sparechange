<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\sparechange\elements\Donor;
use justinholtweb\sparechange\Plugin;
use yii\console\ExitCode;

/**
 * Donor privacy from the command line — for erasure requests from donors with no account.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonorsController extends Controller
{
    /**
     * Anonymizes the donor with this email address. Their gifts stay in the ledger without their
     * personal details.
     */
    public function actionAnonymize(string $email): int
    {
        $donor = Donor::find()->email($email)->one();

        if ($donor === null) {
            $this->stderr("No donor uses that address.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }

        if ($this->interactive && !$this->confirm("Anonymize {$donor->getName()} and scrub their personal details from {$donor->donationCount} donations?")) {
            return ExitCode::OK;
        }

        Plugin::getInstance()->donors->anonymize($donor);
        $this->stdout("Donor {$donor->id} anonymized.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}
