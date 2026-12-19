<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\web\Controller;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use function CraftCms\Cms\t;

/**
 * Donations in the control panel: the index, one donation's record and timeline, and the staff
 * actions — record an offline gift as received, enter a manual gift, refund, resend a receipt,
 * clear a review flag. Each action carries its own permission.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonationsController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_DONATIONS);

        return $this->renderTemplate('spare-change/donations/_index');
    }

    public function actionView(int $donationId): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_DONATIONS);
        $donation = $this->donation($donationId);
        $plugin = Plugin::getInstance();
        $gateway = $plugin->gateways->getGatewayByHandle($donation->gateway);

        return $this->renderTemplate('spare-change/donations/_view', [
            'donation' => $donation,
            'gateway' => $gateway,
            'timeline' => $plugin->ledger->getTimeline((int)$donation->id),
            'subscription' => $donation->subscriptionId !== null ? $plugin->subscriptions->getById($donation->subscriptionId) : null,
            'receiptUrl' => $plugin->receipts->receiptUrl($donation),
            'printUrl' => $plugin->receipts->printUrl($donation),
            'canManage' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_MANAGE_DONATIONS),
            'canRefund' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_REFUND_DONATIONS) && $gateway !== null && $gateway->supportsRefunds(),
            'remaining' => Money::toDecimal(max(0, $donation->totalAmount - $donation->refundedAmount), $donation->currency),
        ]);
    }

    public function actionNew(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_MANAGE_DONATIONS);
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('spare-change/donations/_new', [
            'campaigns' => Campaign::find()->status(null)->topLevel()->all(),
            'funds' => $plugin->allows('funds') ? $plugin->funds->getAllFunds() : [],
            'currency' => $plugin->getSettings()->getBaseCurrency(),
            'currencies' => array_values(array_unique(array_merge([$plugin->getSettings()->getBaseCurrency()], $plugin->isPro() ? array_keys($plugin->getSettings()->getExchangeRateMap()) : []))),
            'values' => $this->request->getBodyParams(),
        ]);
    }

    public function actionSaveManual(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE_DONATIONS);

        try {
            $donation = Plugin::getInstance()->donations->createManual($this->request->getBodyParams(), static::currentUser());
        } catch (\InvalidArgumentException $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess(t('Donation recorded.', category: 'spare-change'), ['id' => $donation->id], $donation->getCpEditUrl());
    }

    public function actionMarkReceived(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE_DONATIONS);
        $donation = $this->donation((int)$this->request->getRequiredBodyParam('donationId'));

        $outcome = Plugin::getInstance()->ledger->markReceived($donation, static::currentUser(), (string)$this->request->getBodyParam('note', ''));

        return $outcome === 'applied'
            ? $this->asSuccess(t('Marked as received. The receipt is on its way.', category: 'spare-change'))
            : $this->asFailure(t('This donation can’t be marked as received.', category: 'spare-change'));
    }

    public function actionRefund(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_REFUND_DONATIONS);
        $donation = $this->donation((int)$this->request->getRequiredBodyParam('donationId'));
        $amount = trim((string)$this->request->getBodyParam('amount', ''));

        try {
            $minor = $amount === '' ? null : Money::toMinor($amount, $donation->currency);
            $outcome = Plugin::getInstance()->ledger->refund($donation, $minor, static::currentUser());
        } catch (\Throwable $e) {
            return $this->asFailure(t('The refund didn’t go through: {message}', ['message' => $e->getMessage()], category: 'spare-change'));
        }

        return in_array($outcome, ['applied', 'duplicate'], true)
            ? $this->asSuccess(t('Refund recorded.', category: 'spare-change'))
            : $this->asFailure(t('This donation can’t be refunded.', category: 'spare-change'));
    }

    public function actionResendReceipt(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE_DONATIONS);
        $donation = $this->donation((int)$this->request->getRequiredBodyParam('donationId'));

        if (!$donation->getIsPaid() || !$donation->email) {
            return $this->asFailure(t('Only paid donations with an email address have a receipt to send.', category: 'spare-change'));
        }

        $plugin = Plugin::getInstance();
        $plugin->notifications->send($plugin->notifications::RECEIPT, $donation->email, [
            'donation' => $plugin->notifications->donationVariables($donation),
            'organization' => $plugin->notifications->organization(),
        ], false);

        return $this->asSuccess(t('Receipt sent.', category: 'spare-change'));
    }

    public function actionClearReview(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE_DONATIONS);
        $donation = $this->donation((int)$this->request->getRequiredBodyParam('donationId'));

        $donation->needsReview = false;
        Craft::$app->getElements()->saveElement($donation, false);
        Plugin::getInstance()->ledger->log((int)$donation->id, 'review.cleared', $donation->paymentStatus, $donation->paymentStatus, 'staff', null, static::currentUser()?->id, null, (string)$this->request->getBodyParam('note', '') ?: null);

        return $this->asSuccess(t('Review cleared.', category: 'spare-change'));
    }

    /** Asks the gateway for the payment's state now (for a webhook that never came). */
    public function actionReconcile(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE_DONATIONS);
        $donation = $this->donation((int)$this->request->getRequiredBodyParam('donationId'));
        $plugin = Plugin::getInstance();
        $gateway = $plugin->gateways->getGatewayByHandle($donation->gateway);
        $outcomes = [];

        try {
            foreach ($gateway?->fetchPayment($donation) ?? [] as $event) {
                $outcomes[] = $plugin->ledger->apply($event);
            }
        } catch (\Throwable $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess($outcomes === []
            ? t('The gateway had nothing new to report.', category: 'spare-change')
            : t('Checked with the gateway: {outcomes}.', ['outcomes' => implode(', ', $outcomes)], category: 'spare-change'));
    }

    private function donation(int $id): Donation
    {
        $donation = Donation::find()->id($id)->one();

        if ($donation === null) {
            throw new NotFoundHttpException('Donation not found');
        }

        return $donation;
    }
}
