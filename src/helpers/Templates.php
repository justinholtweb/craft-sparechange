<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\helpers;

use Craft;
use craft\web\View;

/**
 * Rendering Spare Change's own front-end templates, with the site allowed to overrule them.
 *
 * The plugin ships a working campaign page, form, receipt, portal and statement. A site that wants
 * its own markup copies one file from `vendor/…/src/templates/_front/` to
 * `templates/spare-change/_front/` and edits it there: a template that exists in the *site's*
 * templates renders in site mode, everything else falls back to the plugin's copy in control panel
 * mode.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
abstract class Templates
{
    public const PREFIX = 'spare-change/_front/';

    /** @param array<string,mixed> $variables */
    public static function render(string $template, array $variables = []): string
    {
        $path = self::PREFIX . $template;

        return Craft::$app->getView()->renderTemplate($path, $variables, self::modeFor($path));
    }

    public static function modeFor(string $path): string
    {
        return Craft::$app->getView()->doesTemplateExist($path, View::TEMPLATE_MODE_SITE)
            ? View::TEMPLATE_MODE_SITE
            : View::TEMPLATE_MODE_CP;
    }

    /** Whether the site has taken a template over — the settings screen says so. */
    public static function isOverridden(string $template): bool
    {
        return Craft::$app->getView()->doesTemplateExist(self::PREFIX . $template, View::TEMPLATE_MODE_SITE);
    }
}
