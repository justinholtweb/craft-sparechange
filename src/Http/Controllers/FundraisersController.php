<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Query;
use Illuminate\Http\Request;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Plugin;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * Peer-to-peer fundraiser pages (Pro): a signed-in supporter starts or edits their own page
 * under a campaign that allows them.
 */
class FundraisersController
{
    use RespondsWithFlash;

    /**
     * The edition and setting gate. Checked per action, not in a constructor: the router keeps a
     * controller instance, so a constructor check would go stale in a long-running worker.
     */
    private function guard(): void
    {
        $plugin = Plugin::getInstance();

        if (! $plugin->allows('fundraisers') || ! $plugin->getSettings()->fundraisersEnabled) {
            abort(404);
        }
    }

    /** The start / edit page. Anonymous visitors see a prompt to sign in. */
    public function start(Request $request, string $campaignSlug): Response
    {
        $this->guard();

        $parent = Campaign::find()->slug(Query::escapeParam($campaignSlug))->topLevel()->one();

        if ($parent === null || ! $parent->allowFundraisers) {
            abort(404);
        }

        $user = currentUserElement();
        $page = null;
        $pageId = $request->query('page');

        if ($user !== null && is_string($pageId) && ctype_digit($pageId)) {
            $page = Campaign::find()->id((int) $pageId)->parentId($parent->id)->ownerId($user->id)->status(null)->one();
        }

        Plugin::getInstance()->registerFrontendAssets();

        return response(Templates::page('fundraiser', [
            'parent' => $parent,
            'page' => $page,
            'user' => $user,
            'pages' => $user !== null ? Campaign::find()->parentId($parent->id)->ownerId($user->id)->status(null)->all() : [],
            'settings' => Plugin::getInstance()->getSettings(),
        ]))->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request): Response
    {
        $this->guard();

        $user = currentUserElement() ?? abort(403);
        $parent = Campaign::find()->id((int) $request->input('campaign'))->topLevel()->one();

        // The same gate as the start page; Fundraisers::save() checks it again for new pages.
        if ($parent === null || ! $parent->allowFundraisers) {
            abort(404);
        }

        $page = null;
        $pageId = $request->input('page');

        if ($pageId !== null && $pageId !== '') {
            $page = Campaign::find()->id((int) $pageId)->parentId($parent->id)->status(null)->one();

            if ($page === null || $page->ownerId !== $user->id) {
                abort(404);
            }
        }

        $result = Plugin::getInstance()->fundraisers->save($parent, $user, [
            'title' => $request->input('title'),
            'story' => $request->input('story'),
            'goal' => $request->input('goal'),
        ], $page);

        if ($result['errors'] !== []) {
            return $this->asFailure(reset($result['errors']) ?: t('Couldn’t save your page.', category: 'spare-change'), [
                'fundraiserErrors' => $result['errors'],
            ]);
        }

        $saved = $result['page'];
        $message = $saved?->enabled
            ? t('Your fundraiser page is live.', category: 'spare-change')
            : t('Thanks! Your page will go live once we’ve had a look at it.', category: 'spare-change');

        return $this->asSuccess($message, ['url' => $saved?->getUrl()], $saved?->enabled ? $saved->getUrl() : null);
    }
}
