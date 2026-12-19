<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Elements\Queries;

use Closure;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Support\Query;
use DateTime;
use Illuminate\Database\Query\Builder;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use Override;

/**
 * Campaign queries. Statuses are `live`, `upcoming`, `ended`, `pendingApproval` (a fundraiser page
 * waiting for staff) and `disabled`.
 *
 * @extends ElementQuery<Campaign>
 */
class CampaignQuery extends ElementQuery
{
    public const COLUMNS = [
        'parentId', 'ownerId', 'formUid', 'goalType', 'goalAmount', 'goalCount', 'startDate',
        'endDate', 'acceptDonations', 'allowFundraisers', 'approveFundraisers', 'story',
        'raisedAmount', 'donationCount', 'donorCount',
    ];

    #[Override]
    protected string $table = Tables::CAMPAIGNS;

    public mixed $parentId = null;

    /** `true`: campaigns only; `false`: fundraiser pages only. */
    public ?bool $topLevel = null;

    public mixed $ownerId = null;

    public mixed $formUid = null;

    public mixed $acceptDonations = null;

    public mixed $allowFundraisers = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        parent::__construct(Campaign::class, $config);

        $this->query->addSelect(array_map(
            static fn (string $column) => Tables::CAMPAIGNS.".$column as $column",
            self::COLUMNS,
        ));

        $this->beforeQuery(static function (self $query): void {
            $t = Tables::CAMPAIGNS;

            if ($query->topLevel !== null) {
                $query->topLevel ? $query->whereNull("$t.parentId") : $query->whereNotNull("$t.parentId");
            }

            foreach (['parentId', 'ownerId'] as $param) {
                if ($query->$param !== null) {
                    $query->whereNumericParam("$t.$param", $query->$param);
                }
            }

            if ($query->formUid !== null) {
                $query->whereParam("$t.formUid", $query->formUid);
            }

            foreach (['acceptDonations', 'allowFundraisers'] as $bool) {
                if ($query->$bool !== null) {
                    $query->where("$t.$bool", (bool) $query->$bool);
                }
            }
        });
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the results to fundraiser pages under these campaigns.')]
    public function parentId(mixed $value): static
    {
        $this->parentId = $value;

        return $this;
    }

    /** Campaigns only (`true`), or fundraiser pages only (`false`). */
    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the results to campaigns (true) or to fundraiser pages (false).')]
    public function topLevel(?bool $value = true): static
    {
        $this->topLevel = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the results to fundraiser pages owned by these users.')]
    public function ownerId(mixed $value): static
    {
        $this->ownerId = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the results by donation form UID.')]
    public function formUid(mixed $value): static
    {
        $this->formUid = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the results to campaigns taking donations, or not.')]
    public function acceptDonations(mixed $value = true): static
    {
        $this->acceptDonations = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the results to campaigns that allow fundraiser pages, or not.')]
    public function allowFundraisers(mixed $value = true): static
    {
        $this->allowFundraisers = $value;

        return $this;
    }

    #[Override]
    protected function statusCondition(string $status): Closure
    {
        $now = Query::prepareDateForDb(new DateTime);
        $t = Tables::CAMPAIGNS;
        $enabled = static fn (Builder $q) => $q->where('elements.enabled', true)->where('elements_sites.enabled', true);

        return match ($status) {
            Campaign::STATUS_LIVE => static fn (Builder $q) => $q
                ->where($enabled)
                ->where(fn (Builder $q) => $q->whereNull("$t.startDate")->orWhere("$t.startDate", '<=', $now))
                ->where(fn (Builder $q) => $q->whereNull("$t.endDate")->orWhere("$t.endDate", '>', $now)),
            Campaign::STATUS_UPCOMING => static fn (Builder $q) => $q->where($enabled)->where("$t.startDate", '>', $now),
            Campaign::STATUS_ENDED => static fn (Builder $q) => $q->where($enabled)->where("$t.endDate", '<=', $now),
            Campaign::STATUS_PENDING_APPROVAL => static fn (Builder $q) => $q
                ->where('elements.enabled', false)
                ->whereNotNull("$t.parentId"),
            default => parent::statusCondition($status),
        };
    }
}
