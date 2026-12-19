<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers\Concerns;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\User\Elements\User;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * Spare Change's CP screens: a title, crumbs back to the section, and a Twig partial from
 * `resources/templates` for the content.
 */
trait BuildsScreens
{
    /**
     * @param  array<string, string>  $crumbs  label => CP path
     */
    protected function screen(string $title, string $subnav, array $crumbs = []): CpScreenResponse
    {
        $items = [new ActionItem()->label(t('Spare Change', category: 'spare-change'))->href(cp_url('spare-change'))];

        foreach ($crumbs as $label => $path) {
            $items[] = new ActionItem()->label($label)->href(cp_url($path));
        }

        return new CpScreenResponse()
            ->title($title)
            ->selectedSubnavItem($subnav)
            ->crumbs($items);
    }

    protected function user(): User
    {
        return currentUserElement() ?? abort(403);
    }

    protected function can(string $permission): bool
    {
        return (bool) currentUserElement()?->can($permission);
    }
}
