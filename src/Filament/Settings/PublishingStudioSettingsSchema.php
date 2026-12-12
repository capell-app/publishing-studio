<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Settings;

use Capell\Admin\Filament\Contracts\HasSchema;
use Capell\Admin\Filament\Support\HelperText;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

final class PublishingStudioSettingsSchema implements HasSchema
{
    public static function make(Schema $schema): array
    {
        return [
            HelperText::apply(
                Toggle::make('workspaces_enabled')
                    ->label(__('capell-publishing-studio::workspace.settings.workspaces_enabled')),
                'capell-publishing-studio::workspace.settings.workspaces_enabled_helper',
            ),
        ];
    }
}
