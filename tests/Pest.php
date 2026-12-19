<?php

declare(strict_types=1);

use JustinHoltWeb\SpareChange\Tests\TestCase;

/*
 | Every suite runs on a real Craft 6 install with Spare Change installed, on in-memory SQLite
 | (CraftCms\Cms\Plugin\Testing\PluginTestCase), so nothing touches a shared database.
 */
uses(TestCase::class)->in('Unit', 'Feature');
