<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Models;

use CraftCms\Cms\Validation\Rules\HandleRule;

/**
 * A fund or designation a donor can direct a gift to (Pro). Project config.
 *
 * @author Justin Holt
 *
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

    #[\Override]
    public function getRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'handle' => ['required', new HandleRule],
        ];
    }
}
