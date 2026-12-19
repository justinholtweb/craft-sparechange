<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements\Queries;

use craft\elements\db\ElementQuery;
use craft\helpers\Db;
use JustinHoltWeb\SpareChange\Elements\Donor;

/**
 * Donor queries.
 *
 * @method Donor[]|array all($db = null)
 * @method Donor|array|null one($db = null)
 * @extends ElementQuery<int,Donor>
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonorQuery extends ElementQuery
{
    // Properties
    // =========================================================================

    public mixed $email = null;
    public mixed $userId = null;
    public mixed $hasUser = null;
    public mixed $anonymized = null;
    public mixed $erasureRequested = null;

    // Public Methods
    // =========================================================================

    /** Matches the normalised email exactly (case-insensitive by construction). */
    public function email(mixed $value): static
    {
        $this->email = $value;

        return $this;
    }

    public function userId(mixed $value): static
    {
        $this->userId = $value;

        return $this;
    }

    public function hasUser(mixed $value = true): static
    {
        $this->hasUser = $value;

        return $this;
    }

    public function anonymized(mixed $value = true): static
    {
        $this->anonymized = $value;

        return $this;
    }

    public function erasureRequested(mixed $value = true): static
    {
        $this->erasureRequested = $value;

        return $this;
    }

    // Protected Methods
    // =========================================================================

    protected function beforePrepare(): bool
    {
        $this->joinElementTable('sparechange_donors');

        $this->query->addSelect([
            'sparechange_donors.userId',
            'sparechange_donors.email',
            'sparechange_donors.emailNormalized',
            'sparechange_donors.firstName',
            'sparechange_donors.lastName',
            'sparechange_donors.phone',
            'sparechange_donors.address',
            'sparechange_donors.gatewayRefs',
            'sparechange_donors.lifetimeAmount',
            'sparechange_donors.donationCount',
            'sparechange_donors.firstDonationAt',
            'sparechange_donors.lastDonationAt',
            'sparechange_donors.giftAidDeclaredAt',
            'sparechange_donors.erasureRequestedAt',
            'sparechange_donors.anonymizedAt',
        ]);

        if (is_string($this->email) && $this->email !== '') {
            // Exact match on the normalised column, never a parsed param: an email containing `*`
            // or starting with `not ` must not become a wildcard or a negation.
            $this->subQuery->andWhere(['sparechange_donors.emailNormalized' => Donor::normalizeEmail($this->email)]);
        }

        if ($this->userId !== null) {
            $this->subQuery->andWhere(Db::parseParam('sparechange_donors.userId', $this->userId));
        }

        if ($this->hasUser !== null) {
            $this->subQuery->andWhere($this->hasUser ? ['not', ['sparechange_donors.userId' => null]] : ['sparechange_donors.userId' => null]);
        }

        if ($this->anonymized !== null) {
            $this->subQuery->andWhere($this->anonymized ? ['not', ['sparechange_donors.anonymizedAt' => null]] : ['sparechange_donors.anonymizedAt' => null]);
        }

        if ($this->erasureRequested !== null) {
            $this->subQuery->andWhere($this->erasureRequested ? ['not', ['sparechange_donors.erasureRequestedAt' => null]] : ['sparechange_donors.erasureRequestedAt' => null]);
        }

        return parent::beforePrepare();
    }
}
