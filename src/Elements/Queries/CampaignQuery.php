<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements\Queries;

use craft\elements\db\ElementQuery;
use craft\helpers\Db;
use DateTime;
use JustinHoltWeb\SpareChange\Elements\Campaign;

/**
 * Campaign queries.
 *
 * Params are typed `mixed` and normalised in {@see beforePrepare()}: Craft builds element-index
 * sources by assigning straight to public properties, so a narrower type would fatal on a source
 * that passes `':empty:'`.
 *
 * @method Campaign[]|array all($db = null)
 * @method Campaign|array|null one($db = null)
 * @extends ElementQuery<int,Campaign>
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class CampaignQuery extends ElementQuery
{
    // Properties
    // =========================================================================

    public mixed $parentId = null;
    public mixed $ownerId = null;
    public mixed $formUid = null;
    public mixed $acceptDonations = null;
    public mixed $allowFundraisers = null;

    // Public Methods
    // =========================================================================

    public function parentId(mixed $value): static
    {
        $this->parentId = $value;

        return $this;
    }

    /** Only top-level campaigns (not fundraiser pages). */
    public function topLevel(bool $value = true): static
    {
        $this->parentId = $value ? ':empty:' : ':notempty:';

        return $this;
    }

    public function ownerId(mixed $value): static
    {
        $this->ownerId = $value;

        return $this;
    }

    public function formUid(mixed $value): static
    {
        $this->formUid = $value;

        return $this;
    }

    public function acceptDonations(mixed $value = true): static
    {
        $this->acceptDonations = $value;

        return $this;
    }

    public function allowFundraisers(mixed $value = true): static
    {
        $this->allowFundraisers = $value;

        return $this;
    }

    // Protected Methods
    // =========================================================================

    protected function beforePrepare(): bool
    {
        $this->joinElementTable('sparechange_campaigns');

        $this->query->addSelect([
            'sparechange_campaigns.parentId',
            'sparechange_campaigns.ownerId',
            'sparechange_campaigns.formUid',
            'sparechange_campaigns.goalType',
            'sparechange_campaigns.goalAmount',
            'sparechange_campaigns.goalCount',
            'sparechange_campaigns.startDate',
            'sparechange_campaigns.endDate',
            'sparechange_campaigns.acceptDonations',
            'sparechange_campaigns.allowFundraisers',
            'sparechange_campaigns.approveFundraisers',
            'sparechange_campaigns.story',
            'sparechange_campaigns.raisedAmount',
            'sparechange_campaigns.donationCount',
            'sparechange_campaigns.donorCount',
        ]);

        if ($this->parentId !== null) {
            $this->subQuery->andWhere(Db::parseParam('sparechange_campaigns.parentId', $this->parentId));
        }

        if ($this->ownerId !== null) {
            $this->subQuery->andWhere(Db::parseParam('sparechange_campaigns.ownerId', $this->ownerId));
        }

        if ($this->formUid !== null) {
            $this->subQuery->andWhere(Db::parseParam('sparechange_campaigns.formUid', $this->formUid));
        }

        if ($this->acceptDonations !== null) {
            $this->subQuery->andWhere(Db::parseBooleanParam('sparechange_campaigns.acceptDonations', (bool)$this->acceptDonations));
        }

        if ($this->allowFundraisers !== null) {
            $this->subQuery->andWhere(Db::parseBooleanParam('sparechange_campaigns.allowFundraisers', (bool)$this->allowFundraisers));
        }

        return parent::beforePrepare();
    }

    protected function statusCondition(string $status): mixed
    {
        $now = Db::prepareDateForDb(new DateTime());
        $enabled = ['elements.enabled' => true, 'elements_sites.enabled' => true];

        return match ($status) {
            Campaign::STATUS_LIVE => [
                'and',
                $enabled,
                ['or', ['sparechange_campaigns.startDate' => null], ['<=', 'sparechange_campaigns.startDate', $now]],
                ['or', ['sparechange_campaigns.endDate' => null], ['>', 'sparechange_campaigns.endDate', $now]],
            ],
            Campaign::STATUS_UPCOMING => ['and', $enabled, ['>', 'sparechange_campaigns.startDate', $now]],
            Campaign::STATUS_ENDED => ['and', $enabled, ['<=', 'sparechange_campaigns.endDate', $now]],
            Campaign::STATUS_PENDING_APPROVAL => [
                'and',
                ['elements.enabled' => false],
                ['not', ['sparechange_campaigns.parentId' => null]],
            ],
            default => parent::statusCondition($status),
        };
    }
}
