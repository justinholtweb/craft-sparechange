<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\BuildsScreens;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Services\Ledger;
use JustinHoltWeb\SpareChange\Services\Notifications;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * A donation's screen and the staff actions on it. The list is Craft's own element index.
 * Every change to payment state goes through the ledger.
 */
class DonationsController
{
    use BuildsScreens;
    use RespondsWithFlash;

    public function show(int $donationId): CpScreenResponse
    {
        $donation = $this->donation($donationId);
        $plugin = Plugin::getInstance();
        $gateway = $plugin->gateways->getGatewayByHandle($donation->gateway);
        $variables = [
            'donation' => $donation,
            'gateway' => $gateway,
            'timeline' => $plugin->ledger->getTimeline((int) $donation->id),
            'subscription' => $donation->subscriptionId !== null ? $plugin->subscriptions->getById($donation->subscriptionId) : null,
            'receiptUrl' => $plugin->receipts->receiptUrl($donation),
            'printUrl' => $plugin->receipts->printUrl($donation),
            'canManage' => $this->can(Plugin::PERMISSION_MANAGE_DONATIONS),
            'canRefund' => $this->can(Plugin::PERMISSION_REFUND_DONATIONS) && $gateway !== null && $gateway->supportsRefunds(),
            'remaining' => Money::toDecimal(max(0, $donation->totalAmount - $donation->refundedAmount), $donation->currency),
        ];

        return $this->screen(t('Donation {reference}', ['reference' => (string) $donation->reference], category: 'spare-change'), 'donations', [
            t('Donations', category: 'spare-change') => 'spare-change/donations',
        ])
            ->additionalButtonsTemplate('spare-change/donations/_buttons', $variables)
            ->contentTemplate('spare-change/donations/_view', $variables)
            ->metaSidebarTemplate('spare-change/donations/_meta', $variables);
    }

    /** Record an offline or manual gift: a cheque, cash at an event, a bank transfer. */
    public function create(): CpScreenResponse
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $currencies = array_values(array_unique(array_merge(
            [$settings->getBaseCurrency()],
            $plugin->isPro() ? array_keys($settings->getExchangeRateMap()) : [],
        )));
        $option = static fn (string $label, string|int $value) => ['label' => $label, 'value' => (string) $value];

        $campaigns = [$option(t('No campaign', category: 'spare-change'), '')];

        foreach (Campaign::find()->status(null)->topLevel()->all() as $campaign) {
            $campaigns[] = $option((string) $campaign->title, (int) $campaign->id);
        }

        $nodes = [
            Callout::make('sc-manual', t('For gifts that arrived outside the website. It is recorded as an offline gift, marked received by you, and given the next receipt number.', category: 'spare-change')),
            Field::make(t('Amount', category: 'spare-change'), Text::make('amount')->inputMode('decimal'))->required(),
            Field::make(t('Currency', category: 'spare-change'), Choice::make('currency')->options(array_map(static fn (string $c) => $option($c, $c), $currencies))),
            Field::make(t('Campaign', category: 'spare-change'), Choice::make('campaignId')->options($campaigns)),
        ];

        if ($plugin->allows('funds')) {
            $funds = [$option(t('Unrestricted', category: 'spare-change'), '')];

            foreach ($plugin->funds->getAllFunds() as $fund) {
                $funds[] = $option($fund->name, (string) $fund->uid);
            }

            $nodes[] = Field::make(t('Fund', category: 'spare-change'), Choice::make('fundUid')->options($funds));
        }

        array_push($nodes,
            Field::make(t('First name', category: 'spare-change'), Text::make('firstName')),
            Field::make(t('Last name', category: 'spare-change'), Text::make('lastName')),
            Field::make(t('Email'), Text::make('email')->inputType('email'))
                ->instructions(t('Links the gift to the donor with this address and sends them the receipt.', category: 'spare-change')),
            Field::make(t('Hide their name publicly', category: 'spare-change'), Lightswitch::make('isAnonymous')),
            Field::make(t('Note for the timeline', category: 'spare-change'), Textarea::make('note')->rows(3))
                ->instructions(t('Cheque number, date banked, who took it.', category: 'spare-change')),
            Field::make(t('Test donation', category: 'spare-change'), Lightswitch::make('testMode'))
                ->instructions(t('Kept out of totals and numbered from the separate TEST sequence.', category: 'spare-change')),
        );

        return $this->screen(t('Record a donation', category: 'spare-change'), 'donations', [
            t('Donations', category: 'spare-change') => 'spare-change/donations',
        ])
            ->redirectUrl(cp_url('spare-change/donations'))
            ->ui(
                Ui::make($nodes),
                new UiContext(values: ['currency' => $settings->getBaseCurrency(), 'campaignId' => '', 'fundUid' => '']),
                ['submit' => ['method' => 'post', 'url' => cp_url('spare-change/donations')]],
            );
    }

    public function store(Request $request): Response
    {
        try {
            $donation = Plugin::getInstance()->donations->createManual($request->all(), $this->user());
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['amount' => [$e->getMessage()]]);
        }

        return $this->asSuccess(t('Donation recorded.', category: 'spare-change'), ['id' => $donation->id], $donation->getCpEditUrl());
    }

    public function markReceived(Request $request, int $donationId): Response
    {
        $donation = $this->donation($donationId);
        $outcome = Plugin::getInstance()->ledger->markReceived($donation, $this->user(), (string) $request->input('note', ''));

        return $outcome === Ledger::OUTCOME_APPLIED
            ? $this->asSuccess(t('Marked as received. The receipt is on its way.', category: 'spare-change'))
            : $this->asFailure(t('This donation can’t be marked as received.', category: 'spare-change'));
    }

    public function refund(Request $request, int $donationId): Response
    {
        $donation = $this->donation($donationId);
        $amount = trim((string) $request->input('amount', ''));

        try {
            $minor = $amount === '' ? null : Money::toMinor($amount, $donation->currency);
            $outcome = Plugin::getInstance()->ledger->refund($donation, $minor, $this->user());
        } catch (Throwable $e) {
            return $this->asFailure(t('The refund didn’t go through: {message}', ['message' => $e->getMessage()], category: 'spare-change'));
        }

        return in_array($outcome, [Ledger::OUTCOME_APPLIED, Ledger::OUTCOME_DUPLICATE], true)
            ? $this->asSuccess(t('Refund recorded.', category: 'spare-change'))
            : $this->asFailure(t('This donation can’t be refunded.', category: 'spare-change'));
    }

    public function resendReceipt(int $donationId): Response
    {
        $donation = $this->donation($donationId);

        if (! $donation->getIsPaid() || ! $donation->email) {
            return $this->asFailure(t('Only paid donations with an email address have a receipt to send.', category: 'spare-change'));
        }

        $notifications = Plugin::getInstance()->notifications;
        $notifications->send(Notifications::RECEIPT, $donation->email, [
            'donation' => $notifications->donationVariables($donation),
            'organization' => $notifications->organization(),
        ], false);

        return $this->asSuccess(t('Receipt sent.', category: 'spare-change'));
    }

    public function clearReview(Request $request, int $donationId): Response
    {
        $donation = $this->donation($donationId);
        $donation->needsReview = false;
        Elements::saveElement($donation, false);

        $note = trim((string) $request->input('note', ''));
        Plugin::getInstance()->ledger->log((int) $donation->id, 'review.cleared', $donation->paymentStatus, $donation->paymentStatus, 'staff', null, $this->user()->id, null, $note !== '' ? $note : null);

        return $this->asSuccess(t('Review cleared.', category: 'spare-change'));
    }

    /** Asks the gateway for the payment's state now (for a webhook that never came). */
    public function reconcile(int $donationId): Response
    {
        $donation = $this->donation($donationId);
        $plugin = Plugin::getInstance();
        $gateway = $plugin->gateways->getGatewayByHandle($donation->gateway);
        $outcomes = [];

        try {
            foreach ($gateway?->fetchPayment($donation) ?? [] as $event) {
                $outcomes[] = $plugin->ledger->apply($event);
            }
        } catch (Throwable $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess($outcomes === []
            ? t('The gateway had nothing new to report.', category: 'spare-change')
            : t('Checked with the gateway: {outcomes}.', ['outcomes' => implode(', ', $outcomes)], category: 'spare-change'));
    }

    private function donation(int $id): Donation
    {
        return Donation::find()->id($id)->one() ?? abort(404);
    }
}
