<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers\Concerns;

use CraftCms\Cms\Config\GeneralConfig;

/** Forms, funds and the campaign layout are project config: editable only where admin changes are. */
trait RequiresAdminChanges
{
    protected function allowAdminChanges(): bool
    {
        return (bool) app(GeneralConfig::class)->allowAdminChanges;
    }

    protected function requireAdminChanges(): void
    {
        abort_unless($this->allowAdminChanges(), 403, 'Spare Change’s configuration can only be changed where admin changes are allowed.');
    }
}
