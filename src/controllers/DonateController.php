<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\sparechange\helpers\Templates;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\web\assets\frontend\FrontendAsset;
use yii\web\Response;

/**
 * The public donation form posts here. The only anonymous write path that starts money moving.
 *
 * CSRF-protected (the form renders the token), spam-checked before anything is built, and every
 * value checked against the form's configuration by {@see \justinholtweb\sparechange\services\Donations}.
 * Every spam refusal returns the same message, so a bot learns nothing about which check caught it.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonateController extends Controller
{
    protected array|bool|int $allowAnonymous = ['start'];

    public function actionStart(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $input = $this->request->getBodyParams();
        $ipHash = $plugin->spam->ipHash((string)$this->request->getUserIP());

        if (($reason = $plugin->spam->check($input, $ipHash)) !== null) {
            Craft::info("Refused a donation start: $reason", 'spare-change');

            return $this->fail(['form' => Craft::t('spare-change', 'We couldn’t take your donation just now. Please wait a moment and try again.')], $input);
        }

        $result = $plugin->donations->start(
            $input,
            Craft::$app->getUser()->getIdentity(),
            $ipHash,
            is_string($input['cancelUrl'] ?? null) ? $input['cancelUrl'] : $this->request->getReferrer(),
        );

        if ($result['errors'] !== [] || $result['donation'] === null || $result['start'] === null) {
            return $this->fail($result['errors'], $input);
        }

        $donation = $result['donation'];
        $start = $result['start'];
        $receiptUrl = $plugin->receipts->receiptUrl($donation);

        if ($this->request->getAcceptsJson()) {
            return $this->asJson([
                'success' => true,
                'reference' => $donation->reference,
                'redirect' => $start->redirectUrl,
                'clientSecret' => $start->clientSecret,
                'returnUrl' => $plugin->receipts->receiptUrl($donation, ['sc' => 1]),
                'receiptUrl' => $receiptUrl,
            ]);
        }

        if ($start->redirectUrl !== null) {
            return $this->redirect($start->redirectUrl);
        }

        if ($start->clientSecret !== null) {
            // Payment Element without the inline script: a page that mounts it.
            Craft::$app->getView()->registerAssetBundle(FrontendAsset::class);

            return $this->renderTemplate(Templates::PREFIX . 'pay', [
                'donation' => $donation,
                'clientSecret' => $start->clientSecret,
                'stripe' => $plugin->gateways->getGatewayByHandle('stripe')?->getClientConfig($donation->testMode) ?? [],
                'returnUrl' => $plugin->receipts->receiptUrl($donation, ['sc' => 1]),
                'settings' => $plugin->getSettings(),
            ], Templates::modeFor(Templates::PREFIX . 'pay'));
        }

        return $this->redirect($receiptUrl);
    }

    /**
     * @param array<string,string> $errors
     * @param array<string,mixed> $input
     */
    private function fail(array $errors, array $input): ?Response
    {
        if ($this->request->getAcceptsJson()) {
            return $this->asJson(['success' => false, 'errors' => $errors])->setStatusCode(400);
        }

        Craft::$app->getUrlManager()->setRouteParams([
            'spareChangeErrors' => $errors,
            'spareChangeValues' => array_intersect_key($input, array_flip(['amount', 'customAmount', 'frequency', 'currency', 'gateway', 'firstName', 'lastName', 'email', 'phone', 'address', 'comment', 'fund', 'tribute', 'anonymous', 'giftAid', 'coverFees'])),
        ]);
        $this->setFailFlash(reset($errors) ?: Craft::t('spare-change', 'Please check your donation and try again.'));

        return null;
    }
}
