<?php

declare(strict_types=1);

use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Tests\TestCase;

/*
 | Every suite runs on a real Craft 6 install with Spare Change installed, on in-memory SQLite
 | (CraftCms\Cms\Plugin\Testing\PluginTestCase), so nothing touches a shared database.
 */
uses(TestCase::class)->in('Unit', 'Feature');

// Pro isn't on sale yet (see Plugin::$offerPro), but its code is covered here.
Plugin::$offerPro = true;
