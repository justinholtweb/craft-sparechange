<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements\Queries;

use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\ElementQuery;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Donor;
use Override;

/**
 * Donor queries.
 *
 * @extends ElementQuery<Donor>
 */
class DonorQuery extends ElementQuery
{
    public const COLUMNS = [
        'userId', 'email', 'emailNormalized', 'firstName', 'lastName', 'phone', 'address',
        'gatewayRefs', 'lifetimeAmount', 'donationCount', 'firstDonationAt', 'lastDonationAt',
        'giftAidDeclaredAt', 'erasureRequestedAt', 'anonymizedAt',
    ];

    #[Override]
    protected string $table = Tables::DONORS;

    public mixed $email = null;

    public mixed $userId = null;

    public mixed $hasUser = null;

    public mixed $anonymized = null;

    public mixed $erasureRequested = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        parent::__construct(Donor::class, $config);

        $this->query->addSelect(array_map(
            static fn (string $column) => Tables::DONORS.".$column as $column",
            self::COLUMNS,
        ));

        $this->beforeQuery(static function (self $query): void {
            $t = Tables::DONORS;

            // Exact match on the normalised column, never a parsed param: an email containing `*`
            // or starting with `not ` must not become a wildcard or a negation.
            if (is_string($query->email) && $query->email !== '') {
                $query->where("$t.emailNormalized", Donor::normalizeEmail($query->email));
            }

            if ($query->userId !== null) {
                $query->whereNumericParam("$t.userId", $query->userId);
            }

            foreach (['hasUser' => 'userId', 'anonymized' => 'anonymizedAt', 'erasureRequested' => 'erasureRequestedAt'] as $param => $column) {
                if ($query->$param !== null) {
                    $query->$param ? $query->whereNotNull("$t.$column") : $query->whereNull("$t.$column");
                }
            }
        });
    }

    #[ElementQueryParam(ElementQueryParamType::String, 'Narrows the results to the donor with this email address (case-insensitive, exact).')]
    public function email(mixed $value): static
    {
        $this->email = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the results by linked user ID.')]
    public function userId(mixed $value): static
    {
        $this->userId = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the results to donors with a user account, or without one.')]
    public function hasUser(mixed $value = true): static
    {
        $this->hasUser = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the results to anonymized donors, or not.')]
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
}
