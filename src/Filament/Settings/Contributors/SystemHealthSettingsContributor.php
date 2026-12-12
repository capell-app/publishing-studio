<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Settings\Contributors;

use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;

final class SystemHealthSettingsContributor implements DashboardSettingsContributor
{
    /**
     * @return list<array{key: string, label: string, group: string, section?: DashboardWidgetSectionEnum}>
     */
    public function settingsKeys(): array
    {
        return [
            ['key' => 'registry_health', 'label' => 'Registry health', 'group' => 'System health', 'section' => DashboardWidgetSectionEnum::Health],
            ['key' => 'migrations_health', 'label' => 'Migrations health', 'group' => 'System health', 'section' => DashboardWidgetSectionEnum::Health],
            ['key' => 'packages_installed', 'label' => 'Packages installed', 'group' => 'System health', 'section' => DashboardWidgetSectionEnum::Health],
            ['key' => 'tailwind_build_status', 'label' => 'Tailwind build status', 'group' => 'System health', 'section' => DashboardWidgetSectionEnum::Health],
            ['key' => 'workspace_merge_history', 'label' => 'Workspace merge history', 'group' => 'System health', 'section' => DashboardWidgetSectionEnum::Health],
        ];
    }
}
