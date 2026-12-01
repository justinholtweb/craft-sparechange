<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\elements\Donor;
use justinholtweb\sparechange\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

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
            return $this->asFailure(Craft::t('spare-change', 'An anonymized donor can’t be edited.'));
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
            return $this->asModelFailure($donor, Craft::t('spare-change', 'Couldn’t save the donor.'), 'donor');
        }

        return $this->asModelSuccess($donor, Craft::t('spare-change', 'Donor saved.'));
    }

    public function actionAnonymize(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_ANONYMIZE_DONORS);
        $donor = $this->donor((int)$this->request->getRequiredBodyParam('donorId'));

        Plugin::getInstance()->donors->anonymize($donor);

        return $this->asSuccess(Craft::t('spare-change', 'Donor anonymized. Their gifts stay in the ledger without their personal details.'));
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
