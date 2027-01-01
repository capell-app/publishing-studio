<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Schemas;

use Capell\Admin\Data\Configurators\ConfiguratorContextData;
use Capell\Admin\Filament\Contracts\FormConfigurator;
use Capell\PublishingStudio\Data\WorkspaceSettingsData;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Models\Workspace;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class WorkspaceForm implements FormConfigurator
{
    public static function configure(Schema $configurator, ?ConfiguratorContextData $context = null): Schema
    {
        return $configurator->components([
            Section::make(__('capell-publishing-studio::workspace.release.summary_title'))
                ->icon('heroicon-o-rocket-launch')
                ->visible(fn (?Workspace $record): bool => $record instanceof Workspace && $record->kind === WorkspaceKindEnum::Release)
                ->schema([
                    Livewire::make('capell-publishing-studio::release-workspace-summary-panel'),
                ]),
            Section::make(__('capell-publishing-studio::workflow.actions.approval_history'))
                ->icon('heroicon-o-chat-bubble-left-right')
                ->collapsible()
                ->visible(fn (?Workspace $record): bool => $record instanceof Workspace && $record->approvals()->exists())
                ->schema([
                    Livewire::make('capell-publishing-studio::workspace-approval-history'),
                ]),
            TextInput::make('name')
                ->label(__('capell-admin::table.name'))
                ->required()
                ->maxLength(255),
            TextInput::make('slug')
                ->label(__('capell-admin::table.key'))
                ->maxLength(255)
                ->helperText(__('capell-admin::generic.workspace_slug_helper')),
            Textarea::make('description')
                ->label(__('capell-publishing-studio::workspace.description_label'))
                ->rows(3),
            ColorPicker::make('color')
                ->label(__('capell-publishing-studio::workspace.colour_label')),
            Section::make(__('capell-admin::workspace.workflow.title'))
                ->icon('heroicon-o-user-group')
                ->description(__('capell-admin::workspace.workflow.section_description'))
                ->collapsible()
                ->collapsed()
                ->schema([
                    TextEntry::make('roles_overview')
                        ->label(__('capell-admin::workspace.workflow.roles_label'))
                        ->state(new HtmlString(__('capell-admin::workspace.workflow.roles_overview'))),
                    TextInput::make('settings.required_approval_levels')
                        ->label(__('capell-admin::workspace.workflow.approvals_required'))
                        ->helperText(__('capell-publishing-studio::workspace.approval.required_helper'))
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(10)
                        ->required()
                        ->default(WorkspaceSettingsData::DEFAULT_APPROVAL_LEVELS)
                        // A workspace made without settings needs the default number, so that is what it shows.
                        ->formatStateUsing(fn (mixed $state): mixed => $state ?? WorkspaceSettingsData::DEFAULT_APPROVAL_LEVELS),
                ]),
        ]);
    }
}
