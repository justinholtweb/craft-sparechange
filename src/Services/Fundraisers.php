<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Helpers\Money;
use JustinHoltWeb\SpareChange\Plugin;

use function CraftCms\Cms\t;

/**
 * Peer-to-peer fundraiser pages (Pro): a supporter's own page under a campaign.
 *
 * A fundraiser page is a {@see Campaign} with a `parentId` and an `ownerId`. Its gifts count
 * towards its own goal and its parent's. Supporters must be signed in; a campaign can ask staff to
 * approve each page before it goes live (it is saved disabled until then). The story is plain
 * text, escaped on output — a stranger's page never gets to write HTML.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class Fundraisers
{
    // Constants
    // =========================================================================

    /** Pages one supporter may run under a single campaign. */
    public const MAX_PER_CAMPAIGN = 3;

    // Public Methods
    // =========================================================================

    /**
     * Creates or updates a supporter's page.
     *
     * @param  array<string,mixed>  $input  title, story, goal (decimal)
     * @return array{page:?Campaign,errors:array<string,string>}
     */
    public function save(Campaign $parent, User $user, array $input, ?Campaign $page = null): array
    {
        $errors = [];

        if ($page === null) {
            if (! $parent->allowFundraisers || $parent->parentId !== null || ! $parent->getIsAcceptingDonations()) {
                return ['page' => null, 'errors' => ['campaign' => t('This campaign doesn’t take fundraiser pages.', category: 'spare-change')]];
            }

            $existing = (int) Campaign::find()->parentId($parent->id)->ownerId($user->id)->status(null)->count();

            if ($existing >= self::MAX_PER_CAMPAIGN) {
                return ['page' => null, 'errors' => ['campaign' => t('You already have the most fundraiser pages this campaign allows.', category: 'spare-change')]];
            }
        } elseif ($page->ownerId !== $user->id || $page->parentId !== $parent->id) {
            return ['page' => null, 'errors' => ['campaign' => t('You can only edit your own fundraiser page.', category: 'spare-change')]];
        }

        $title = trim((string) ($input['title'] ?? ''));
        $story = trim((string) ($input['story'] ?? ''));
        $goal = trim((string) ($input['goal'] ?? ''));

        if ($title === '' || mb_strlen($title) > 120) {
            $errors['title'] = t('Give your page a title (up to 120 characters).', category: 'spare-change');
        }

        if (mb_strlen($story) > 5000) {
            $errors['story'] = t('Keep your story under 5,000 characters.', category: 'spare-change');
        }

        $goalAmount = 0;

        if ($goal !== '') {
            try {
                $goalAmount = Money::toMinor($goal, Plugin::getInstance()->getSettings()->getBaseCurrency());
            } catch (\InvalidArgumentException) {
                $errors['goal'] = t('Enter your goal as an amount, like 500.', category: 'spare-change');
            }

            if ($goalAmount < 0) {
                $errors['goal'] = t('Enter your goal as an amount, like 500.', category: 'spare-change');
            }
        }

        if ($errors !== []) {
            return ['page' => $page, 'errors' => $errors];
        }

        $isNew = $page === null;
        $page ??= new Campaign([
            'parentId' => $parent->id,
            'ownerId' => $user->id,
            'enabled' => ! $parent->approveFundraisers,
            'acceptDonations' => true,
        ]);

        $page->title = $title;
        $page->story = $story !== '' ? $story : null;
        $page->goalType = $goalAmount > 0 ? 'amount' : 'none';
        $page->goalAmount = $goalAmount;

        if ($isNew) {
            $page->slug = ElementHelper::generateSlug($title.' '.($user->firstName ?: $user->username));
        }

        if (! Elements::saveElement($page)) {
            return ['page' => $page, 'errors' => array_map(static fn (array $e) => (string) reset($e), $page->errors()->getMessages())];
        }

        return ['page' => $page, 'errors' => []];
    }

    /**
     * @return Campaign[] A user's pages, any status.
     */
    public function getPagesForUser(User $user): array
    {
        return Campaign::find()->ownerId($user->id)->topLevel(false)->status(null)->all();
    }
}
