<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Services;

use craft\base\Component;
use craft\helpers\ArrayHelper;
use craft\helpers\StringHelper;
use JustinHoltWeb\SpareChange\Models\Fund;

use function CraftCms\Cms\t;

/**
 * Funds and designations (Pro), in project config (`spare-change.funds.{uid}`).
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Funds extends Component
{
    // Constants
    // =========================================================================

    public const CONFIG_KEY = 'spare-change.funds';

    // Properties
    // =========================================================================

    /** @var Fund[]|null */
    private ?array $_funds = null;

    /** @var Fund[] Registered in code with {@see register()}, keyed by handle. */
    private array $_runtime = [];

    // Public Methods
    // =========================================================================

    /**
     * @return Fund[] In sort order.
     */
    public function getAllFunds(): array
    {
        if ($this->_funds !== null) {
            return $this->_funds;
        }

        $funds = [];

        foreach ((array)(Craft::$app->getProjectConfig()->get(self::CONFIG_KEY) ?? []) as $uid => $data) {
            if (is_array($data)) {
                $fund = new Fund();
                $fund->setAttributes($data, false);
                $fund->uid = (string)$uid;
                $funds[] = $fund;
            }
        }

        foreach ($this->_runtime as $fund) {
            $funds[] = $fund;
        }

        usort($funds, static fn(Fund $a, Fund $b) => [$a->sortOrder, $a->name] <=> [$b->sortOrder, $b->name]);

        return $this->_funds = $funds;
    }

    /** @return Fund[] */
    public function getEnabledFunds(): array
    {
        return array_values(array_filter($this->getAllFunds(), static fn(Fund $f) => $f->enabled));
    }

    public function getFundByUid(string $uid): ?Fund
    {
        return ArrayHelper::firstWhere($this->getAllFunds(), 'uid', $uid);
    }

    public function getFundByHandle(string $handle): ?Fund
    {
        return ArrayHelper::firstWhere($this->getAllFunds(), 'handle', $handle);
    }

    public function saveFund(Fund $fund, bool $runValidation = true): bool
    {
        if ($runValidation && !$fund->validate()) {
            return false;
        }

        $existing = $this->getFundByHandle($fund->handle);

        if ($existing !== null && $existing->uid !== $fund->uid) {
            $fund->addError('handle', t('That handle is already in use.', category: 'spare-change'));

            return false;
        }

        $fund->uid ??= StringHelper::UUID();
        Craft::$app->getProjectConfig()->set(self::CONFIG_KEY . '.' . $fund->uid, $fund->getConfig(), "Save fund “{$fund->handle}”");
        $this->_funds = null;

        return true;
    }

    public function deleteFund(Fund $fund): bool
    {
        if ($fund->uid === null) {
            return false;
        }

        Craft::$app->getProjectConfig()->remove(self::CONFIG_KEY . '.' . $fund->uid, "Delete fund “{$fund->handle}”");
        $this->_funds = null;

        return true;
    }

    /**
     * Defines a fund in code rather than project config — for a module that ships its own, or a
     * test suite that must not take the project-config lock. Lives for the request only.
     */
    public function register(Fund $fund): void
    {
        $fund->uid ??= StringHelper::UUID();
        $this->_runtime[$fund->handle] = $fund;
        $this->_funds = null;
    }

    public function reset(): void
    {
        $this->_funds = null;
    }
}
