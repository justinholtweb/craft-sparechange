<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\SpareChange\Database\Sql;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Enums\DonationStatus;
use JustinHoltWeb\SpareChange\Plugin;

/**
 * Campaign totals and the campaign field layout.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class Campaigns
{
    // Constants
    // =========================================================================

    public const CONFIG_FIELD_LAYOUT_KEY = 'spare-change.campaignFieldLayout';

    // Public Methods
    // =========================================================================

    public function getCampaignById(int $id): ?Campaign
    {
        return Campaign::find()->id($id)->status(null)->one();
    }

    public function getCampaignBySlug(string $slug): ?Campaign
    {
        return Campaign::find()->slug(Query::escapeParam($slug))->status(null)->one();
    }

    /**
     * Recomputes a campaign's totals — and its parent's, since a fundraiser page's gifts count
     * towards both. Always from the ledger, never an increment.
     */
    public function recomputeTotals(int $campaignId): void
    {
        $parentId = DB::table(Tables::CAMPAIGNS)->where('id', $campaignId)->value('parentId');

        $this->recomputeOne($campaignId);

        if ($parentId) {
            $this->recomputeOne((int) $parentId);
        }
    }

    /**
     * Recent public gifts for a donor wall. Names honour each donor's "give anonymously".
     *
     * @return Donation[]
     */
    public function getRecentDonations(Campaign $campaign, int $limit = 10): array
    {
        return Donation::find()
            ->campaignId($this->familyIds((int) $campaign->id))
            ->paymentStatus(DonationStatus::countingValues())
            ->testMode(false)
            ->orderBy(Tables::DONATIONS.'.paidAt', 'desc')
            ->limit($limit)
            ->all();
    }

    /** The campaign and its fundraiser pages. @return int[] */
    public function familyIds(int $campaignId): array
    {
        $children = DB::table(Tables::CAMPAIGNS)->where('parentId', $campaignId)->pluck('id')->all();

        return array_merge([$campaignId], array_map('intval', $children));
    }

    // Field layout (project config)
    // -------------------------------------------------------------------------

    public function handleChangedFieldLayout(ConfigEvent $event): void
    {
        $data = $event->newValue;

        if (! is_array($data) || $data === [] || ! is_array($config = reset($data)) || $config === []) {
            Fields::deleteLayoutsByType(Campaign::class);

            return;
        }

        $layout = FieldLayout::createFromConfig($config);
        $layout->id = Fields::getLayoutByType(Campaign::class)?->id;
        $layout->type = Campaign::class;
        $layout->uid = (string) key($data);
        Fields::saveLayout($layout, false);
    }

    public function saveFieldLayout(FieldLayout $layout): bool
    {
        $layout->type = Campaign::class;

        if (! $layout->uid) {
            $layout->uid = Fields::getLayoutByType(Campaign::class)->uid ?? (string) Str::uuid();
        }

        ProjectConfig::set(self::CONFIG_FIELD_LAYOUT_KEY, [$layout->uid => $layout->getConfig()], 'Save the campaign field layout');

        return true;
    }

    // Private Methods
    // =========================================================================

    private function recomputeOne(int $campaignId): void
    {
        $ids = $this->familyIds($campaignId);
        $where = ['campaignId' => $ids, 'testMode' => false, 'paymentStatus' => DonationStatus::countingValues()];

        $row = Sql::applyWhere(DB::table(Tables::DONATIONS), $where)
            ->selectRaw(Plugin::getInstance()->donors->netBaseExpression().' as net, COUNT(*) as n, COUNT(DISTINCT '.Sql::column('donorId').') as donors')
            ->first();

        Sql::update(Tables::CAMPAIGNS, [
            'raisedAmount' => (int) ($row->net ?? 0),
            'donationCount' => (int) ($row->n ?? 0),
            'donorCount' => (int) ($row->donors ?? 0),
        ], ['id' => $campaignId], false);

        ElementCaches::invalidateForElementType(Campaign::class);
    }
}
