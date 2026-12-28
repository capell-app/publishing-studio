<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Settings;

use Capell\Admin\Filament\Contracts\HasSchema;
use Capell\Admin\Filament\Support\HelperText;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

final class PublishingStudioSettingsSchema implements HasSchema
{
    public static function make(Schema $schema): array
    {
        $sites = Site::query()->orderBy('name')->get(['id', 'name']);

        return [
            ...$sites->map(static fn (Site $site): Toggle => HelperText::apply(
                Toggle::make('approvals.' . $site->id)
                    ->label($sites->count() === 1
                        ? __('capell-publishing-studio::workspace.settings.approvals')
                        : __('capell-publishing-studio::workspace.settings.approvals_on_site', ['site' => $site->name]))
                    // Before the update stored it, the switch shows how the site works now, so saving keeps that.
                    ->formatStateUsing(static fn (): bool => PublishingStudioSettings::approvalsOn($site->id)),
                'capell-publishing-studio::workspace.settings.approvals_helper',
            ))->values()->all(),
            HelperText::apply(
                Toggle::make('workspaces_enabled')
                    ->label(__('capell-publishing-studio::workspace.settings.workspaces_enabled')),
                'capell-publishing-studio::workspace.settings.workspaces_enabled_helper',
            ),
        ];
    }
}
