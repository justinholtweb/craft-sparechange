<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Plugin;

/**
 * Anonymizes the donor with an email address, for an erasure request from somebody who never had
 * an account. Their gifts stay in the ledger without their personal details.
 */
class DonorsAnonymizeCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'spare-change:donors:anonymize {email : The donor’s email address}';

    #[\Override]
    protected $description = 'Anonymizes the donor with this email address; their gifts stay in the ledger.';

    #[\Override]
    protected $aliases = ['spare-change/donors/anonymize'];

    public function handle(): int
    {
        $donor = Donor::find()->email((string) $this->argument('email'))->one();

        if ($donor === null) {
            $this->error('No donor uses that address.');

            return self::FAILURE;
        }

        if ($this->input->isInteractive() && ! $this->confirm("Anonymize {$donor->getName()} and scrub their personal details from {$donor->donationCount} donations?")) {
            return self::SUCCESS;
        }

        Plugin::getInstance()->donors->anonymize($donor);
        $this->info("Donor {$donor->id} anonymized.");

        return self::SUCCESS;
    }
}
