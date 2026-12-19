<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\web\Controller;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Models\DonationForm;
use JustinHoltWeb\SpareChange\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use function CraftCms\Cms\t;

/**
 * Donation forms (project config): admin-only, and only where admin changes are allowed.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class FormsController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireAdmin();

        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('spare-change/settings/forms/_index', [
            'forms' => Plugin::getInstance()->forms->getAllForms(),
        ]);
    }

    public function actionEdit(?string $formUid = null, ?DonationForm $donationForm = null): Response
    {
        $plugin = Plugin::getInstance();

        if ($donationForm === null) {
            if ($formUid !== null) {
                $donationForm = $plugin->forms->getFormByUid($formUid) ?? throw new NotFoundHttpException('Form not found');
            } else {
                $donationForm = new DonationForm(['currency' => $plugin->getSettings()->getBaseCurrency(), 'levels' => [['amount' => 2500], ['amount' => 5000], ['amount' => 10000]]]);
            }
        }

        $levels = [];

        foreach ($donationForm->levels as $level) {
            $levels[] = ['amount' => Money::toDecimal((int)($level['amount'] ?? 0), $donationForm->currency), 'label' => (string)($level['label'] ?? '')];
        }

        return $this->renderTemplate('spare-change/settings/forms/_edit', [
            'donationForm' => $donationForm,
            'levelRows' => $levels,
            'isPro' => $plugin->isPro(),
            'funds' => $plugin->funds->getAllFunds(),
            'gateways' => $plugin->gateways->getAllGateways(),
            'commerce' => $plugin->commerceBridge->isAvailable(),
            'minDecimal' => Money::toDecimal($donationForm->minAmount, $donationForm->currency),
            'maxDecimal' => $donationForm->maxAmount > 0 ? Money::toDecimal($donationForm->maxAmount, $donationForm->currency) : '',
            'defaultDecimal' => $donationForm->defaultAmount > 0 ? Money::toDecimal($donationForm->defaultAmount, $donationForm->currency) : '',
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $plugin = Plugin::getInstance();
        $request = $this->request;
        $uid = $request->getBodyParam('uid');
        $form = $uid ? ($plugin->forms->getFormByUid((string)$uid) ?? throw new NotFoundHttpException()) : new DonationForm();
        $currency = Money::isCurrency($request->getBodyParam('currency')) ? strtoupper((string)$request->getBodyParam('currency')) : $form->currency;
        $errors = [];

        $levels = [];

        foreach ((array)$request->getBodyParam('levels', []) as $row) {
            $value = trim((string)($row['amount'] ?? ''));

            if ($value === '') {
                continue;
            }

            try {
                $levels[] = ['amount' => Money::toMinor($value, $currency), 'label' => trim((string)($row['label'] ?? ''))];
            } catch (\InvalidArgumentException) {
                $errors[] = t('“{value}” isn’t an amount.', ['value' => $value], category: 'spare-change');
            }
        }

        $minor = static function(mixed $value) use ($currency, &$errors): int {
            $value = trim((string)$value);

            if ($value === '') {
                return 0;
            }

            try {
                return Money::toMinor($value, $currency);
            } catch (\InvalidArgumentException) {
                $errors[] = t('“{value}” isn’t an amount.', ['value' => $value], category: 'spare-change');

                return 0;
            }
        };

        $form->setAttributes([
            'name' => $request->getBodyParam('name'),
            'handle' => $request->getBodyParam('handle'),
            'currency' => $currency,
            'currencies' => array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', implode(',', (array)$request->getBodyParam('currencies', []))) ?: []))),
            'levels' => $levels,
            'defaultAmount' => $minor($request->getBodyParam('defaultAmount')),
            'allowCustomAmount' => (bool)$request->getBodyParam('allowCustomAmount'),
            'minAmount' => $minor($request->getBodyParam('minAmount')) ?: 100,
            'maxAmount' => $minor($request->getBodyParam('maxAmount')),
            'frequencies' => array_values(array_filter((array)$request->getBodyParam('frequencies', ['once']))) ?: ['once'],
            'defaultFrequency' => (string)$request->getBodyParam('defaultFrequency', 'once'),
            'feeRecovery' => (string)$request->getBodyParam('feeRecovery', DonationForm::FEES_OFF),
            'feeRecoveryDefault' => (bool)$request->getBodyParam('feeRecoveryDefault'),
            'tributes' => (bool)$request->getBodyParam('tributes'),
            'funds' => array_values(array_filter((array)$request->getBodyParam('funds', []))),
            'defaultFund' => (string)$request->getBodyParam('defaultFund', ''),
            'gateways' => array_values(array_filter((array)$request->getBodyParam('gateways', []))),
            'askAddress' => (bool)$request->getBodyParam('askAddress'),
            'askPhone' => (bool)$request->getBodyParam('askPhone'),
            'allowAnonymous' => (bool)$request->getBodyParam('allowAnonymous'),
            'allowComment' => (bool)$request->getBodyParam('allowComment'),
            'giftAid' => (bool)$request->getBodyParam('giftAid'),
            'paymentMode' => (string)$request->getBodyParam('paymentMode', 'standalone'),
            'heading' => (string)$request->getBodyParam('heading', ''),
            'intro' => (string)$request->getBodyParam('intro', ''),
            'submitLabel' => (string)$request->getBodyParam('submitLabel', ''),
        ], false);

        foreach ($errors as $error) {
            $form->addError('levels', $error);
        }

        if ($errors !== [] || !$plugin->forms->saveForm($form)) {
            Craft::$app->getUrlManager()->setRouteParams(['donationForm' => $form, 'formUid' => $form->uid]);

            return $this->asFailure(t('Couldn’t save the form.', category: 'spare-change'));
        }

        return $this->asSuccess(t('Form saved.', category: 'spare-change'), [], 'spare-change/settings/forms');
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);
        $plugin = Plugin::getInstance();
        $form = $plugin->forms->getFormByUid((string)$this->request->getRequiredBodyParam('uid')) ?? throw new NotFoundHttpException();
        $plugin->forms->deleteForm($form);

        return $this->asSuccess(t('Form deleted.', category: 'spare-change'), [], 'spare-change/settings/forms');
    }
}
