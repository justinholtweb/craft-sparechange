<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Jobs;

use craft\queue\BaseJob;
use JustinHoltWeb\SpareChange\Plugin;

use function CraftCms\Cms\t;

/**
 * Sends one of Spare Change's system messages from the queue, so a webhook request never waits
 * on SMTP. Variables are plain arrays — no elements are serialised into the queue.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class SendEmail extends BaseJob
{
    public string $key = '';
    public string $to = '';
    /** @var array<string,mixed> */
    public array $variables = [];

    public function execute($queue): void
    {
        Plugin::getInstance()->notifications->sendNow($this->key, $this->to, $this->variables);
    }

    protected function defaultDescription(): ?string
    {
        return t('Sending a donation email', category: 'spare-change');
    }
}
