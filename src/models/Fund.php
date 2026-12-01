<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\models;

use craft\base\Model;
use craft\validators\HandleValidator;

/**
 * A fund or designation a donor can direct a gift to (Pro). Project config.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class Fund extends Model
{
    // Properties
    // =========================================================================

    public ?string $uid = null;
    public string $name = '';
    public string $handle = '';
    public string $description = '';
    public bool $enabled = true;
    public int $sortOrder = 0;

    // Public Methods
    // =========================================================================

    /** @return array<string,mixed> */
    public function getConfig(): array
    {
        return [
            'name' => $this->name,
            'handle' => $this->handle,
            'description' => $this->description,
            'enabled' => $this->enabled,
            'sortOrder' => $this->sortOrder,
        ];
    }

    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        return [
            [['name', 'handle'], 'required'],
            [['name'], 'string', 'max' => 255],
            [['handle'], HandleValidator::class],
        ];
    }
}
