<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Http\Controllers\Concerns\BuildsScreens;
use RuntimeException;

/** "New campaign": an unpublished draft, opened in Craft's own element editor. */
class CampaignsController
{
    use BuildsScreens;

    public function create(Request $request): RedirectResponse
    {
        $user = $this->user();
        $campaign = new Campaign;
        $campaign->enabled = true;
        $campaign->siteId = Sites::getPrimarySite()->id;

        abort_unless($campaign->canSave($user), 403, 'User not authorized to create campaigns.');

        $campaign->title = is_string($title = $request->query('title')) ? $title : null;
        $campaign->slug = ElementHelper::tempSlug();
        $campaign->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);

        if (! Drafts::saveElementAsDraft($campaign, $user->id, markAsSaved: false)) {
            throw new RuntimeException('Couldn’t create a campaign: '.implode(', ', $campaign->errors()->all()));
        }

        return redirect($campaign->getCpEditUrl());
    }
}
