<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Helpers;

use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateResolver;

use function CraftCms\Cms\pageTemplate;
use function CraftCms\Cms\template;

/**
 * Rendering Spare Change's own front-end templates, with the site allowed to overrule them.
 *
 * The plugin ships a working campaign page, form, receipt, portal and statement in
 * `resources/site/`, registered as the `_spare-change` site template root. A site overrides one by
 * copying it to `templates/_spare-change/<name>.twig` (Craft 6's convention), or to
 * `templates/spare-change/_front/<name>.twig`, where Spare Change 5 looked, so an upgraded site's
 * overrides keep working.
 */
final class Templates
{
    /** Spare Change 5's override path, still honoured. */
    public const LEGACY_PREFIX = 'spare-change/_front/';

    /** The site template root the plugin registers for its own templates. */
    public const ROOT = '_spare-change/';

    /** @param array<string,mixed> $variables */
    public static function render(string $template, array $variables = []): string
    {
        return template(self::path($template), $variables, TemplateMode::Site);
    }

    /**
     * A whole page: the page lifecycle runs (head and body HTML, registered assets).
     *
     * @param  array<string,mixed>  $variables
     */
    public static function page(string $template, array $variables = []): string
    {
        return pageTemplate(self::path($template), $variables, TemplateMode::Site);
    }

    /** The name to render: the 5.x override if the site has one, otherwise the plugin root. */
    public static function path(string $template): string
    {
        return self::isLegacyOverride($template) ? self::LEGACY_PREFIX.$template : self::ROOT.$template;
    }

    /** Whether the site has taken a template over, either way. The settings screen says so. */
    public static function isOverridden(string $template): bool
    {
        if (self::isLegacyOverride($template)) {
            return true;
        }

        $own = dirname(__DIR__, 2).'/resources/site/'.$template.'.twig';
        $root = app(TemplateResolver::class);

        // The `_spare-change` root resolves to the project's copy before the plugin's.
        return $root->exists(self::ROOT.$template, TemplateMode::Site)
            && ! self::resolvesTo(self::ROOT.$template, $own);
    }

    private static function isLegacyOverride(string $template): bool
    {
        return app(TemplateResolver::class)->exists(self::LEGACY_PREFIX.$template, TemplateMode::Site);
    }

    private static function resolvesTo(string $name, string $file): bool
    {
        $resolved = app(TemplateResolver::class)->resolve($name, TemplateMode::Site);

        return is_string($resolved) && realpath($resolved) === realpath($file);
    }
}
