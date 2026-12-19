<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donor;
use JustinHoltWeb\SpareChange\Plugin;

beforeEach(function () {
    $this->makeForm();
    $this->campaign = $this->makeCampaign();
});

it('recomputes totals, lists webhooks and retries them from the console', function () {
    $d = $this->start($this->input($this->campaign, ['gateway' => 'offline']));
    $this->pay($d, 'offline-chk-1');
    DB::table('sparechange_campaigns')->where('id', $this->campaign->id)->update(['raisedAmount' => 1]);

    $this->artisan('spare-change:donations:recompute')->assertSuccessful();
    expect(Campaign::find()->id($this->campaign->id)->one()->raisedAmount)->toBe(2500);

    $this->artisan('spare-change:webhooks:list')->expectsOutput('No webhook deliveries.')->assertSuccessful();
    $this->artisan('spare-change:webhooks:retry')->assertSuccessful();
    $this->artisan('spare-change:donations:reconcile', ['--hours' => 1])->assertSuccessful();
});

it('keeps the Spare Change 5 command names as aliases', function () {
    $this->artisan('craft:spare-change/donations/recompute')->assertSuccessful();
});

it('anonymizes a donor by email from the console, and refuses an unknown one', function () {
    $d = $this->start($this->input($this->campaign, ['gateway' => 'offline', 'email' => 'chk-console@example.test']));
    $this->pay($d, 'offline-chk-2');

    $this->artisan('spare-change:donors:anonymize', ['email' => 'chk-nobody@example.test', '--no-interaction' => true])->assertFailed();
    $this->artisan('spare-change:donors:anonymize', ['email' => 'chk-console@example.test', '--no-interaction' => true])->assertSuccessful();

    expect(Donor::find()->email('chk-console@example.test')->exists())->toBeFalse();
});

it('dry-runs statements on Pro and refuses on Lite', function () {
    $this->artisan('spare-change:statements:send', ['year' => (int) date('Y'), '--dry-run' => true])->assertSuccessful();

    $this->switchEdition(Plugin::EDITION_LITE);
    $this->artisan('spare-change:statements:send', ['--dry-run' => true])->assertFailed();
});

it('renames Spare Change 5’s class names on upgrade, and running it again changes nothing', function () {
    DB::table(Table::ELEMENTS)->where('id', $this->campaign->id)->update(['type' => 'justinholtweb\\sparechange\\elements\\Campaign']);
    expect(Campaign::find()->id($this->campaign->id)->exists())->toBeTrue(); // the table join still finds it…

    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_19_000000_upgrade_to_craft_6.php';
    $migration->up();
    $migration->up();

    expect(DB::table(Table::ELEMENTS)->where('id', $this->campaign->id)->value('type'))->toBe(Campaign::class)
        ->and(Elements::getElementById((int) $this->campaign->id))->toBeInstanceOf(Campaign::class);
});
