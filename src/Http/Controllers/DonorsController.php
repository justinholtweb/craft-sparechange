<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\web\Controller;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use function CraftCms\Cms\t;

/**
 * Donors in the control panel: the index, a donor's record, editing their details, and
 * anonymising them on request.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonorsController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_DONORS);

        return $this->renderTemplate('spare-change/donors/_index');
    }

    public function actionView(int $donorId, ?Donor $donor = null): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_DONORS);
        $donor ??= $this->donor($donorId);
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('spare-change/donors/_view', [
            'donor' => $donor,
            'donations' => Donation::find()->donorId($donor->id)->orderBy(['elements.dateCreated' => SORT_DESC])->limit(200)->all(),
            'subscriptions' => $plugin->subscriptions->getByDonor((int)$donor->id),
            'years' => $plugin->allows('statements') ? $plugin->statements->yearsFor($donor) : [],
            'canManage' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_MANAGE_DONORS),
            'canAnonymize' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_ANONYMIZE_DONORS),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE_DONORS);
        $donor = $this->donor((int)$this->request->getRequiredBodyParam('donorId'));

        if ($donor->getIsAnonymized()) {
            return $this->asFailure(t('An anonymized donor can’t be edited.', category: 'spare-change'));
        }

        foreach (['email', 'firstName', 'lastName', 'phone'] as $attribute) {
            $value = $this->request->getBodyParam($attribute);

            if ($value !== null) {
                $donor->$attribute = trim((string)$value) !== '' ? trim((string)$value) : null;
            }
        }

        $address = $this->request->getBodyParam('address');

        if (is_array($address)) {
            $donor->setAddress($address);
        }

        if (!Craft::$app->getElements()->saveElement($donor)) {
            return $this->asModelFailure($donor, t('Couldn’t save the donor.', category: 'spare-change'), 'donor');
        }

        return $this->asModelSuccess($donor, t('Donor saved.', category: 'spare-change'));
    }

    public function actionAnonymize(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_ANONYMIZE_DONORS);
        $donor = $this->donor((int)$this->request->getRequiredBodyParam('donorId'));

        Plugin::getInstance()->donors->anonymize($donor);

        return $this->asSuccess(t('Donor anonymized. Their gifts stay in the ledger without their personal details.', category: 'spare-change'));
    }

    private function donor(int $id): Donor
    {
        $donor = Donor::find()->id($id)->one();

        if ($donor === null) {
            throw new NotFoundHttpException('Donor not found');
        }

        return $donor;
    }
}
