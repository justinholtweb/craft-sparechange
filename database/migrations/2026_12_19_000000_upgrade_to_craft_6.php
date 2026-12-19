<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Elements\Donor;

/**
 * Brings a Spare Change 5 install onto Spare Change 6.
 *
 * Spare Change's classes moved from `justinholtweb\sparechange\…` to `JustinHoltWeb\SpareChange\…`.
 * Craft stores element class names in `elements.type` (campaigns, donations, donors, and their
 * drafts and revisions) and `fieldlayouts.type` (the campaign layout); nothing else Spare Change
 * stores names a class. The tables themselves are unchanged.
 *
 * Exact matches only, so running it again changes nothing, and on a fresh install there is
 * nothing to change.
 */
return new class extends Migration
{
    private const MAP = [
        'justinholtweb\\sparechange\\elements\\Campaign' => Campaign::class,
        'justinholtweb\\sparechange\\elements\\Donation' => Donation::class,
        'justinholtweb\\sparechange\\elements\\Donor' => Donor::class,
    ];

    public function up(): void
    {
        $renamed = 0;

        foreach ([Table::ELEMENTS, Table::FIELDLAYOUTS] as $table) {
            foreach (self::MAP as $old => $new) {
                $renamed += DB::table($table)->where('type', $old)->update(['type' => $new]);
            }
        }

        if ($renamed > 0) {
            Log::info("Spare Change: renamed Spare Change 5 class names on {$renamed} rows.");
        }
    }
};
