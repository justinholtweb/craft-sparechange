<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use justinholtweb\sparechange\elements\Campaign;
use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\enums\DonationStatus;
use justinholtweb\sparechange\Plugin;
use justinholtweb\sparechange\records\Table;

/**
 * Campaign totals and the campaign field layout.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Campaigns extends Component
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
        return Campaign::find()->slug(Db::escapeParam($slug))->status(null)->one();
    }

    /**
     * Recomputes a campaign's totals — and its parent's, since a fundraiser page's gifts count
     * towards both. Always from the ledger, never an increment.
     */
    public function recomputeTotals(int $campaignId): void
    {
        $parentId = (new Query())->select(['parentId'])->from(Table::CAMPAIGNS)->where(['id' => $campaignId])->scalar();

        $this->recomputeOne($campaignId);

        if ($parentId) {
            $this->recomputeOne((int)$parentId);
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
            ->campaignId($this->familyIds((int)$campaign->id))
            ->paymentStatus(DonationStatus::countingValues())
            ->testMode(false)
            ->orderBy(['sparechange_donations.paidAt' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    /** The campaign and its fundraiser pages. @return int[] */
    public function familyIds(int $campaignId): array
    {
        $children = (new Query())->select(['id'])->from(Table::CAMPAIGNS)->where(['parentId' => $campaignId])->column();

        return array_merge([$campaignId], array_map('intval', $children));
    }

    // Field layout (project config)
    // -------------------------------------------------------------------------

    public function handleChangedFieldLayout(\craft\events\ConfigEvent $event): void
    {
        $data = $event->newValue;
        $fields = Craft::$app->getFields();

        if (empty($data) || empty($config = reset($data))) {
            $fields->deleteLayoutsByType(Campaign::class);

            return;
        }

        $layout = \craft\models\FieldLayout::createFromConfig($config);
        $layout->id = $fields->getLayoutByType(Campaign::class)->id;
        $layout->type = Campaign::class;
        $layout->uid = key($data);
        $fields->saveLayout($layout, false);
    }

    public function saveFieldLayout(\craft\models\FieldLayout $layout): bool
    {
        $layout->type = Campaign::class;

        if (!$layout->uid) {
            $layout->uid = Craft::$app->getFields()->getLayoutByType(Campaign::class)->uid ?? \craft\helpers\StringHelper::UUID();
        }

        Craft::$app->getProjectConfig()->set(self::CONFIG_FIELD_LAYOUT_KEY, [$layout->uid => $layout->getConfig()], 'Save the campaign field layout');

        return true;
    }

    // Private Methods
    // =========================================================================

    private function recomputeOne(int $campaignId): void
    {
        $ids = $this->familyIds($campaignId);
        $where = ['campaignId' => $ids, 'testMode' => false, 'paymentStatus' => DonationStatus::countingValues()];

        $row = (new Query())
            ->select([
                'net' => Plugin::getInstance()->donors->netBaseExpression(),
                'count' => 'COUNT(*)',
                'donors' => 'COUNT(DISTINCT [[donorId]])',
            ])
            ->from(Table::DONATIONS)
            ->where($where)
            ->one();

        Db::update(Table::CAMPAIGNS, [
            'raisedAmount' => (int)($row['net'] ?? 0),
            'donationCount' => (int)($row['count'] ?? 0),
            'donorCount' => (int)($row['donors'] ?? 0),
        ], ['id' => $campaignId], [], false);

        Craft::$app->getElements()->invalidateCachesForElementType(Campaign::class);
    }
}
