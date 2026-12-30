<?php

namespace App\Filament\Support;

use Filament\Navigation\NavigationGroup;

/**
 * Collapsed navigation group that keeps Filament's own queue badges intact.
 *
 * Record totals are intentionally not injected here: a bare number on every
 * menu item made queues and record counts indistinguishable. Only actionable
 * queue badges (with their unit in the label) are shown.
 */
final class AdminNavigationGroup extends NavigationGroup
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->collapsed();
    }
}
