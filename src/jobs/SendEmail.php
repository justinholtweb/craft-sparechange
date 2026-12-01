<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\jobs;

use Craft;
use craft\queue\BaseJob;
use justinholtweb\sparechange\Plugin;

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
        return Craft::t('spare-change', 'Sending a donation email');
    }
}
