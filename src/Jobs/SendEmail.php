<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Jobs;

use CraftCms\Cms\Queue\Job;
use JustinHoltWeb\SpareChange\Services\Notifications;
use Override;

use function CraftCms\Cms\t;

/**
 * Sends one of Spare Change's system messages from the queue, so a webhook request never waits
 * on SMTP. Variables are plain arrays: no elements are serialised into the queue.
 */
class SendEmail extends Job
{
    /** @param array<string,mixed> $variables */
    public function __construct(
        public string $key,
        public string $to,
        public array $variables = [],
    ) {
        parent::__construct();
    }

    public function handle(Notifications $notifications): void
    {
        $notifications->sendNow($this->key, $this->to, $this->variables);
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return t('Sending a donation email', category: 'spare-change');
    }
}
