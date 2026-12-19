<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\web\Controller;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Services\Portal;
use JustinHoltWeb\SpareChange\web\assets\frontend\FrontendAsset;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use function CraftCms\Cms\t;

/**
 * The donor portal (Pro): giving history, receipts, statements and recurring gifts.
 *
 * Every action works only on the donor {@see Portal::getCurrentDonor()} returns — a subscription
 * or statement is looked up and then checked to belong to that donor, never taken on the request's
 * word.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class PortalController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function beforeAction($action): bool
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->allows('portal') || !$plugin->getSettings()->portalEnabled) {
            throw new NotFoundHttpException();
        }

        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $key = $this->request->getQueryParam(Portal::LINK_PARAM);

        if (is_string($key) && $key !== '') {
            $plugin->portal->redeem($key);

            // Drop the spent key from the address bar (and from any Referer header).
            return $this->redirect(\craft\helpers\UrlHelper::siteUrl(trim($plugin->getSettings()->portalPath, '/')));
        }

        $donor = $plugin->portal->getCurrentDonor();
        $variables = ['donor' => $donor, 'settings' => $plugin->getSettings()];

        if ($donor !== null) {
            $variables['donations'] = Donation::find()->donorId($donor->id)->testMode(false)->paymentStatus(['not', 'pending', 'abandoned', 'failed'])->orderBy(['sparechange_donations.paidAt' => SORT_DESC])->all();
            $variables['subscriptions'] = $plugin->subscriptions->getByDonor((int)$donor->id);
            $variables['years'] = $plugin->statements->yearsFor($donor);
        }

        return $this->page('portal', $variables);
    }

    /** Emails a one-time sign-in link. The answer is the same whether or not the address gives. */
    public function actionRequestLink(): ?Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $email = trim((string)$this->request->getBodyParam('email'));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && $plugin->spam->hit('portal:' . $plugin->spam->ipHash((string)$this->request->getUserIP()), 10)
        ) {
            $plugin->portal->requestLink($email);
        }

        $message = t('If that address has given to us, a sign-in link is on its way.', category: 'spare-change');

        return $this->request->getAcceptsJson()
            ? $this->asJson(['message' => $message])
            : $this->asSuccess($message);
    }

    public function actionSignOut(): Response
    {
        $this->requirePostRequest();
        Plugin::getInstance()->portal->signOut();

        return $this->redirect(\craft\helpers\UrlHelper::siteUrl(trim(Plugin::getInstance()->getSettings()->portalPath, '/')));
    }

    /** A year's statement: for the signed-in donor, or by the signed link in the email. */
    public function actionStatement(int $year): Response
    {
        $plugin = Plugin::getInstance();
        $donor = $plugin->portal->getCurrentDonor();
        $donorId = $this->request->getQueryParam('donor');

        if ($donorId !== null && ctype_digit((string)$donorId) && $plugin->statements->verifyAccess((int)$donorId, $year, $this->request->getQueryParam('access'))) {
            $donor = $plugin->donors->getDonorById((int)$donorId);
        }

        if ($donor === null || $donor->getIsAnonymized() || !$plugin->allows('statements')) {
            throw new NotFoundHttpException();
        }

        return $this->page('statement', [
            'donor' => $donor,
            'statement' => $plugin->statements->forDonor($donor, $year),
            'organization' => $plugin->notifications->organization(),
            'settings' => $plugin->getSettings(),
        ]);
    }

    /** Cancels one of the signed-in donor's own recurring gifts. */
    public function actionCancelSubscription(): ?Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $donor = $plugin->portal->getCurrentDonor();
        $subscription = $plugin->subscriptions->getByReference((string)$this->request->getRequiredBodyParam('subscription'));

        if ($donor === null || $subscription === null || $subscription->donorId !== $donor->id) {
            throw new NotFoundHttpException();
        }

        try {
            $plugin->subscriptions->cancel($subscription);
        } catch (\Throwable $e) {
            Craft::error("Portal cancel failed for {$subscription->reference}: {$e->getMessage()}", 'spare-change');

            return $this->asFailure(t('We couldn’t cancel that just now. Please try again or contact us.', category: 'spare-change'));
        }

        return $this->asSuccess(t('Your recurring gift has been cancelled.', category: 'spare-change'));
    }

    /** Updates the signed-in donor's own name, phone and address. Email is their identity; it stays. */
    public function actionSaveDetails(): ?Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $donor = $plugin->portal->getCurrentDonor();

        if ($donor === null) {
            throw new NotFoundHttpException();
        }

        $donor->firstName = mb_substr(trim((string)$this->request->getBodyParam('firstName', $donor->firstName)), 0, 255) ?: $donor->firstName;
        $donor->lastName = mb_substr(trim((string)$this->request->getBodyParam('lastName', $donor->lastName)), 0, 255);
        $donor->phone = mb_substr(trim((string)$this->request->getBodyParam('phone', $donor->phone)), 0, 64) ?: null;
        $address = $this->request->getBodyParam('address');

        if (is_array($address)) {
            $donor->setAddress(array_intersect_key(array_map(static fn($v) => mb_substr(trim((string)$v), 0, 255), array_filter($address, 'is_scalar')), array_flip(['line1', 'line2', 'city', 'region', 'postalCode', 'country'])));
        }

        if (!Craft::$app->getElements()->saveElement($donor)) {
            return $this->asModelFailure($donor, t('Couldn’t save your details.', category: 'spare-change'), 'donor');
        }

        return $this->asSuccess(t('Your details are saved.', category: 'spare-change'));
    }

    private function page(string $template, array $variables): Response
    {
        Craft::$app->getView()->registerAssetBundle(FrontendAsset::class);
        $this->response->getHeaders()->set('Cache-Control', 'private, no-store');

        return $this->renderTemplate(Templates::PREFIX . $template, $variables, Templates::modeFor(Templates::PREFIX . $template));
    }
}
