<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\web\Controller;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\web\assets\frontend\FrontendAsset;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use function CraftCms\Cms\t;

/**
 * Supporters starting and editing their own fundraiser pages (Pro). Signed-in users only.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class FundraisersController extends Controller
{
    protected array|bool|int $allowAnonymous = ['start'];

    public function beforeAction($action): bool
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->allows('fundraisers') || !$plugin->getSettings()->fundraisersEnabled) {
            throw new NotFoundHttpException();
        }

        return parent::beforeAction($action);
    }

    /** The start / edit page. Anonymous visitors see a prompt to sign in. */
    public function actionStart(string $campaignSlug): Response
    {
        $parent = Campaign::find()->slug(\craft\helpers\Db::escapeParam($campaignSlug))->topLevel()->one();

        if ($parent === null || !$parent->allowFundraisers) {
            throw new NotFoundHttpException();
        }

        $user = Craft::$app->getUser()->getIdentity();
        $page = null;
        $pageId = $this->request->getQueryParam('page');

        if ($user !== null && $pageId !== null && ctype_digit((string)$pageId)) {
            $page = Campaign::find()->id((int)$pageId)->parentId($parent->id)->ownerId($user->id)->status(null)->one();
        }

        Craft::$app->getView()->registerAssetBundle(FrontendAsset::class);

        return $this->renderTemplate(Templates::PREFIX . 'fundraiser', [
            'parent' => $parent,
            'page' => $page,
            'user' => $user,
            'pages' => $user !== null ? Campaign::find()->parentId($parent->id)->ownerId($user->id)->status(null)->all() : [],
            'settings' => Plugin::getInstance()->getSettings(),
        ], Templates::modeFor(Templates::PREFIX . 'fundraiser'));
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireLogin();

        $user = Craft::$app->getUser()->getIdentity();
        $parent = Campaign::find()->id((int)$this->request->getRequiredBodyParam('campaign'))->topLevel()->one();

        if ($parent === null || $user === null) {
            throw new NotFoundHttpException();
        }

        $page = null;
        $pageId = $this->request->getBodyParam('page');

        if ($pageId !== null && $pageId !== '') {
            $page = Campaign::find()->id((int)$pageId)->parentId($parent->id)->status(null)->one();

            if ($page === null || $page->ownerId !== $user->id) {
                throw new NotFoundHttpException();
            }
        }

        $result = Plugin::getInstance()->fundraisers->save($parent, $user, [
            'title' => $this->request->getBodyParam('title'),
            'story' => $this->request->getBodyParam('story'),
            'goal' => $this->request->getBodyParam('goal'),
        ], $page);

        if ($result['errors'] !== []) {
            Craft::$app->getUrlManager()->setRouteParams(['fundraiserErrors' => $result['errors']]);

            return $this->asFailure(reset($result['errors']) ?: t('Couldn’t save your page.', category: 'spare-change'));
        }

        $saved = $result['page'];
        $message = $saved?->enabled
            ? t('Your fundraiser page is live.', category: 'spare-change')
            : t('Thanks! Your page will go live once we’ve had a look at it.', category: 'spare-change');

        return $this->asSuccess($message, ['url' => $saved?->getUrl()], $saved?->enabled ? $saved->getUrl() : null);
    }
}
