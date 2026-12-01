<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\helpers\Templates;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\web\assets\frontend\FrontendAsset;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The public pages: a campaign, and a donation's thank-you / receipt page.
 *
 * The receipt page is reached only with its signed `access` key. When the donor arrives back from
 * a gateway, the page asks the gateway — with our own credentials — what happened to *this*
 * donation's payment; the query string only says which object to look up. Nothing on this page is
 * marked paid because a browser came back.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class FrontController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    /** A campaign's page (the element route lands here). */
    public function actionCampaign(int $campaignId): Response
    {
        $campaign = Craft::$app->getUrlManager()->getMatchedElement();

        if (!$campaign instanceof Campaign || (int)$campaign->id !== $campaignId) {
            $campaign = Campaign::find()->id($campaignId)->one();
        }

        if (!$campaign instanceof Campaign) {
            throw new NotFoundHttpException();
        }

        $settings = Plugin::getInstance()->getSettings();

        if ($settings->campaignTemplate !== '' && Craft::$app->getView()->doesTemplateExist($settings->campaignTemplate, \craft\web\View::TEMPLATE_MODE_SITE)) {
            return $this->renderTemplate($settings->campaignTemplate, ['campaign' => $campaign], \craft\web\View::TEMPLATE_MODE_SITE);
        }

        return $this->page('campaign', ['campaign' => $campaign]);
    }

    /** Thank-you page and receipt. */
    public function actionDonation(string $reference): Response
    {
        $plugin = Plugin::getInstance();
        $access = $this->request->getQueryParam('access');

        if (!$plugin->receipts->verifyAccess($reference, $access)) {
            throw new NotFoundHttpException();
        }

        $donation = $plugin->donations->getDonationByReference($reference);

        if ($donation === null) {
            throw new NotFoundHttpException();
        }

        if ($this->request->getQueryParam('sc') === '1' && !$donation->getIsPaid()) {
            $donation = $this->confirmWithGateway($donation);
        }

        $gateway = $plugin->gateways->getGatewayByHandle($donation->gateway);

        return $this->page($this->request->getQueryParam('print') ? 'receipt' : 'donation', [
            'donation' => $donation,
            'gateway' => $gateway,
            'instructions' => $gateway instanceof \justinholtweb\sparechange\gateways\Offline ? $gateway->getInstructions() : '',
            'organization' => $plugin->notifications->organization(),
            'statusUrl' => \craft\helpers\UrlHelper::actionUrl('spare-change/front/status', ['reference' => $reference, 'access' => $access]),
            'printUrl' => $plugin->receipts->printUrl($donation),
            'subscription' => $donation->subscriptionId !== null ? $plugin->subscriptions->getById($donation->subscriptionId) : null,
        ]);
    }

    /** The thank-you page polls this while a payment is confirming. */
    public function actionStatus(string $reference): Response
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->receipts->verifyAccess($reference, $this->request->getQueryParam('access'))) {
            throw new NotFoundHttpException();
        }

        $donation = $plugin->donations->getDonationByReference($reference);

        if ($donation === null) {
            throw new NotFoundHttpException();
        }

        return $this->asJson([
            'status' => $donation->paymentStatus,
            'paid' => $donation->getIsPaid(),
            'receiptNumber' => $donation->receiptNumber,
        ]);
    }

    // Private Methods
    // =========================================================================

    /**
     * Asks the gateway about this donation's payment and applies the authenticated answer.
     */
    private function confirmWithGateway(Donation $donation): Donation
    {
        $plugin = Plugin::getInstance();
        $gateway = $plugin->gateways->getGatewayByHandle($donation->gateway);

        if ($gateway === null) {
            return $donation;
        }

        try {
            foreach ($gateway->completeReturn($donation, $this->request->getQueryParams()) as $event) {
                $plugin->ledger->apply($event);
            }
        } catch (\Throwable $e) {
            // The webhook will still arrive; the page shows "confirming" meanwhile.
            Craft::warning("Could not confirm {$donation->reference} on return: {$e->getMessage()}", 'spare-change');
        }

        return $plugin->donations->getDonationByReference((string)$donation->reference) ?? $donation;
    }

    /** Named `page()`: `Controller::render()` is public, so a private `render()` is a fatal. */
    private function page(string $template, array $variables): Response
    {
        Craft::$app->getView()->registerAssetBundle(FrontendAsset::class);

        return $this->renderTemplate(Templates::PREFIX . $template, $variables + [
            'settings' => Plugin::getInstance()->getSettings(),
        ], Templates::modeFor(Templates::PREFIX . $template));
    }
}
