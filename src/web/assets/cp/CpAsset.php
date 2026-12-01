<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset as CraftCpAsset;

/**
 * Spare Change's control panel stylesheet and the little script behind its action buttons.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class CpAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CraftCpAsset::class];
        $this->css = ['cp.css'];
        $this->js = ['cp.js'];

        parent::init();
    }
}
