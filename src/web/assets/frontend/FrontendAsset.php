<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\web\assets\frontend;

use craft\web\AssetBundle;

/**
 * The default front end: a small stylesheet and a progressive-enhancement script. No framework,
 * no build step. The form works without the script (Stripe Checkout and PayPal are plain
 * redirects); the script adds live totals, fee recovery maths and the embedded Payment Element.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class FrontendAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->css = ['spare-change.css'];
        $this->js = ['spare-change.js'];
        $this->jsOptions = ['defer' => true];

        parent::init();
    }
}
