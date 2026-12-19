<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use craft\base\Component;
use craft\helpers\Queue;
use craft\models\SystemMessage;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Gateways\Offline;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Jobs\SendEmail;
use JustinHoltWeb\SpareChange\Models\Edition;
use JustinHoltWeb\SpareChange\Plugin;

use function CraftCms\Cms\t;

/**
 * Donation email, as Craft system messages (Utilities → System Messages) so every letter can be
 * reworded without touching a template file.
 *
 * Variables are plain arrays of strings, never elements: system messages may be rendered in
 * Craft's Twig sandbox, which refuses native element attributes, and an array is what survives a
 * trip through the queue.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Notifications extends Component
{
    // Constants
    // =========================================================================

    public const RECEIPT = 'spare_change_receipt';
    public const PLEDGE = 'spare_change_pledge';
    public const ADMIN = 'spare_change_admin_notice';
    public const TRIBUTE = 'spare_change_tribute';
    public const PORTAL_LINK = 'spare_change_portal_link';
    public const STATEMENT = 'spare_change_statement';

    // Static Methods
    // =========================================================================

    /**
     * @return SystemMessage[]
     */
    public static function systemMessages(): array
    {
        return [
            new SystemMessage([
                'key' => self::RECEIPT,
                'heading' => t('When a donation is paid (donor receipt)', category: 'spare-change'),
                'subject' => 'Thank you for your gift to {{ organization.name }}',
                'body' => "Dear {{ donation.firstName ?: 'friend' }},\n\nThank you for your {{ donation.frequency|lower }} gift of {{ donation.total }}{% if donation.campaign %} to {{ donation.campaign }}{% endif %}.\n\nReceipt number: {{ donation.receiptNumber }}\nDate: {{ donation.date }}\n{% if donation.fund %}Fund: {{ donation.fund }}\n{% endif %}{% if donation.tribute %}{{ donation.tribute }}\n{% endif %}\nView or print your receipt: {{ donation.receiptUrl }}\n\n{{ organization.name }}\n{% if organization.taxId %}Tax ID: {{ organization.taxId }}\n{% endif %}{{ organization.footer }}",
            ]),
            new SystemMessage([
                'key' => self::PLEDGE,
                'heading' => t('When an offline pledge is made', category: 'spare-change'),
                'subject' => 'Your pledge to {{ organization.name }}',
                'body' => "Dear {{ donation.firstName ?: 'friend' }},\n\nThank you for pledging {{ donation.total }}. Your reference is {{ donation.reference }}.\n\n{{ donation.instructions }}\n\nWe'll send your receipt as soon as your gift arrives.\n\n{{ organization.name }}",
            ]),
            new SystemMessage([
                'key' => self::ADMIN,
                'heading' => t('When a donation is paid (staff notice)', category: 'spare-change'),
                'subject' => 'New donation: {{ donation.total }} from {{ donation.donorName }}',
                'body' => "{{ donation.donorName }} gave {{ donation.total }} ({{ donation.frequency }}){% if donation.campaign %} to {{ donation.campaign }}{% endif %}.\n\nReceipt: {{ donation.receiptNumber }}\nGateway: {{ donation.gateway }}\n{% if donation.comment %}Comment: {{ donation.comment }}\n{% endif %}\n{{ donation.cpUrl }}",
            ]),
            new SystemMessage([
                'key' => self::TRIBUTE,
                'heading' => t('Tribute card (Pro)', category: 'spare-change'),
                'subject' => 'A gift {{ tribute.label|lower }}',
                'body' => "Dear {{ tribute.recipientName ?: 'friend' }},\n\n{{ tribute.from }} has made a gift to {{ organization.name }} {{ tribute.label|lower }}.\n{% if tribute.message %}\n“{{ tribute.message }}”\n{% endif %}\n{{ organization.name }}",
            ]),
            new SystemMessage([
                'key' => self::PORTAL_LINK,
                'heading' => t('Donor portal sign-in link (Pro)', category: 'spare-change'),
                'subject' => 'Your giving history at {{ organization.name }}',
                'body' => "Here is your link to see your giving history, receipts and recurring gifts. It works once and expires in {{ minutes }} minutes:\n\n{{ link }}\n\nIf you didn't ask for this, you can ignore this email.",
            ]),
            new SystemMessage([
                'key' => self::STATEMENT,
                'heading' => t('Annual giving statement (Pro)', category: 'spare-change'),
                'subject' => 'Your {{ year }} giving statement from {{ organization.name }}',
                'body' => "Dear {{ donor.firstName ?: 'friend' }},\n\nThank you for your support in {{ year }}. You gave {{ total }} in {{ count }} {{ count == 1 ? 'gift' : 'gifts' }}.\n\nYour statement for your tax records: {{ statementUrl }}\n\n{{ organization.name }}\n{% if organization.taxId %}Tax ID: {{ organization.taxId }}{% endif %}",
            ]),
        ];
    }

    // Public Methods
    // =========================================================================

    /** Receipt, staff notice and tribute card for a newly paid donation. */
    public function donationPaid(Donation $donation): void
    {
        $settings = Plugin::getInstance()->getSettings();
        $variables = ['donation' => $this->donationVariables($donation), 'organization' => $this->organization()];

        if ($settings->sendReceipts && $donation->email && $donation->anonymizedAt === null) {
            $this->send(self::RECEIPT, $donation->email, $variables);
        }

        foreach ($settings->getNotifyEmails() as $email) {
            $this->send(self::ADMIN, $email, $variables);
        }

        if (Edition::allowsTributes(Plugin::getInstance()->isPro())
            && $settings->sendTributeCards
            && $donation->tributeRecipientEmail
            && $donation->tributeSentAt === null
            && !$donation->isRenewal
        ) {
            $rows = \craft\helpers\Db::update(\JustinHoltWeb\SpareChange\Database\Tables::DONATIONS, [
                'tributeSentAt' => \craft\helpers\Db::prepareDateForDb(new \DateTime()),
            ], ['id' => $donation->id, 'tributeSentAt' => null], [], false);

            if ($rows === 1) {
                $this->send(self::TRIBUTE, $donation->tributeRecipientEmail, [
                    'organization' => $this->organization(),
                    'tribute' => [
                        'label' => $donation->getTributeLabel(),
                        'recipientName' => (string)$donation->tributeRecipientName,
                        'message' => (string)$donation->tributeMessage,
                        'from' => $donation->isAnonymous ? t('Someone', category: 'spare-change') : $donation->getDonorName(),
                    ],
                ]);
            }
        }
    }

    /** Instructions for an offline pledge. */
    public function pledgeReceived(Donation $donation): void
    {
        if (!Plugin::getInstance()->getSettings()->sendReceipts || !$donation->email) {
            return;
        }

        $this->send(self::PLEDGE, $donation->email, ['donation' => $this->donationVariables($donation), 'organization' => $this->organization()]);
    }

    public function portalLink(Donor $donor, string $link): void
    {
        if ($donor->email) {
            $this->send(self::PORTAL_LINK, $donor->email, [
                'link' => $link,
                'minutes' => Plugin::getInstance()->getSettings()->portalLinkMinutes,
                'organization' => $this->organization(),
            ], false);
        }
    }

    public function statement(Donor $donor, int $year, string $total, int $count, string $url): void
    {
        if ($donor->email) {
            $this->send(self::STATEMENT, $donor->email, [
                'donor' => ['firstName' => (string)$donor->firstName, 'name' => $donor->getName()],
                'year' => $year,
                'total' => $total,
                'count' => $count,
                'statementUrl' => $url,
                'organization' => $this->organization(),
            ]);
        }
    }

    /**
     * Queues the message, or sends it now when the settings say so (or `$queue` is false — a
     * sign-in link the donor is waiting for).
     *
     * @param array<string,mixed> $variables
     */
    public function send(string $key, string $to, array $variables, bool $queue = true): void
    {
        if ($queue && Plugin::getInstance()->getSettings()->queueEmails) {
            Queue::push(new SendEmail(['key' => $key, 'to' => $to, 'variables' => $variables]));

            return;
        }

        $this->sendNow($key, $to, $variables);
    }

    /** @param array<string,mixed> $variables */
    public function sendNow(string $key, string $to, array $variables): bool
    {
        try {
            return Craft::$app->getMailer()->composeFromKey($key, $variables)->setTo($to)->send();
        } catch (\Throwable $e) {
            Craft::error("Could not send $key to a donor: {$e->getMessage()}", 'spare-change');

            return false;
        }
    }

    /**
     * Plain values for templates and the queue.
     *
     * @return array<string,string|bool>
     */
    public function donationVariables(Donation $donation): array
    {
        $gateway = Plugin::getInstance()->gateways->getGatewayByHandle($donation->gateway);

        return [
            'reference' => (string)$donation->reference,
            'firstName' => (string)$donation->firstName,
            'donorName' => $donation->getDonorName(),
            'amount' => $donation->getAmountFormatted(),
            'fee' => $donation->feeAmount > 0 ? $donation->getFeeFormatted() : '',
            'total' => $donation->getTotalFormatted(),
            'currency' => $donation->currency,
            'frequency' => $donation->getFrequencyLabel(),
            'isRecurring' => $donation->getFrequency()->isRecurring(),
            'receiptNumber' => (string)$donation->receiptNumber,
            'receiptUrl' => (string)$donation->getReceiptUrl(),
            'date' => Craft::$app->getFormatter()->asDate($donation->paidAt ?? $donation->dateCreated ?? new \DateTime(), 'long'),
            'campaign' => (string)$donation->getCampaign()?->title,
            'fund' => $donation->getFundName(),
            'tribute' => $donation->getTributeLabel(),
            'comment' => (string)$donation->comment,
            'gateway' => $donation->getGatewayName(),
            'instructions' => $gateway instanceof Offline ? $gateway->getInstructions() : '',
            'cpUrl' => (string)\craft\helpers\UrlHelper::cpUrl('spare-change/donations/' . $donation->id),
            'test' => $donation->testMode,
        ];
    }

    /** @return array<string,string> */
    public function organization(): array
    {
        $settings = Plugin::getInstance()->getSettings();

        return [
            'name' => trim($settings->organizationName) !== '' ? trim($settings->organizationName) : Craft::$app->getSystemName(),
            'address' => $settings->organizationAddress,
            'taxId' => $settings->organizationTaxId,
            'footer' => $settings->receiptFooter,
        ];
    }

    /** A formatted base-currency amount (statements). */
    public function base(int $minor): string
    {
        return Money::format($minor, Plugin::getInstance()->getSettings()->getBaseCurrency());
    }
}
