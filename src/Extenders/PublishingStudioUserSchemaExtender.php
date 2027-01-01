<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Extenders;

use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Support\Bridges\AbstractUserResourceBridge;
use Capell\Core\Facades\CapellCore;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\PreviewLinksRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\VersionsRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\WorkspaceApprovalsRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\WorkspaceFieldCommentsRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\WorkspacesRelationManager;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Override;

class PublishingStudioUserSchemaExtender extends AbstractUserResourceBridge
{
    #[Override]
    public function supports(UserSchemaContextData $context): bool
    {
        return $this->shouldLoadBridge();
    }

    /**
     * @return array<int, Component>
     */
    #[Override]
    public function extendSidebarComponents(Schema $schema, UserSchemaContextData $context): array
    {
        if (! $context->record instanceof Model || Gate::denies('viewAny', Workspace::class)) {
            return [];
        }

        return [
            Section::make(__('capell-publishing-studio::workspace.user_bridge.content_workflow'))
                ->icon('heroicon-o-document-check')
                ->compact()
                ->schema([
                    Grid::make(2)
                        ->schema([
                            $this->summaryText('workspaces', fn (): int => WorkspacesRelationManager::scopedQueryForUser($context->record)->count()),
                            $this->summaryText('approvals', fn (): int => WorkspaceApprovalsRelationManager::scopedQueryForUser($context->record)->count()),
                            $this->summaryText('field_comments', fn (): int => WorkspaceFieldCommentsRelationManager::scopedQueryForUser($context->record)->count()),
                            $this->summaryText('preview_links', fn (): int => PreviewLinksRelationManager::scopedQueryForUser($context->record)->count()),
                            $this->summaryText('versions', fn (): int => VersionsRelationManager::scopedQueryForUser($context->record)->count()),
                        ]),
                ]),
        ];
    }

    /**
     * @param  array<int, mixed>  $relationManagers
     * @return array<int, mixed>
     */
    #[Override]
    public function extendRelationManagers(Model $record, array $relationManagers, UserSchemaContextData $context): array
    {
        return [
            ...$relationManagers,
            WorkspacesRelationManager::class,
            WorkspaceApprovalsRelationManager::class,
            WorkspaceFieldCommentsRelationManager::class,
            PreviewLinksRelationManager::class,
            VersionsRelationManager::class,
        ];
    }

    private function shouldLoadBridge(): bool
    {
        return PublishingStudioSettings::workspacesEnabled()
            && CapellCore::isPackageInstalled(PublishingStudioServiceProvider::$packageName);
    }

    private function summaryText(string $translationKey, callable $count): Text
    {
        return Text::make(fn (): string => sprintf(
            '%s: %s',
            __('capell-publishing-studio::workspace.user_bridge.' . $translationKey),
            Number::format($count()),
        ));
    }
}
