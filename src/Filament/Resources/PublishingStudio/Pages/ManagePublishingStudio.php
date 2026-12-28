<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages;

use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\PublishingStudio\Enums\ResourceEnum;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceMergeHistoryFilamentWidget as WorkspaceMergeHistoryWidget;
use Capell\PublishingStudio\Models\Workspace;
use Filament\Resources\Pages\ManageRecords;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Support\Htmlable;
use Override;

class ManagePublishingStudio extends ManageRecords
{
    #[Override]
    public static function getResource(): string
    {
        return AdminSurfaceLookup::resource(ResourceEnum::Workspace);
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-admin::hints.publishing-studio') . ' ' . __('capell-publishing-studio::workspace.pages_only');
    }

    #[Override]
    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    #[Override]
    protected function getActions(): array
    {
        return [
            CreateAction::make(),
            CreateAction::make('createReleaseWorkspace')
                ->label(__('capell-publishing-studio::workspace.release.create_action'))
                ->icon('heroicon-o-rocket-launch')
                ->using(function (array $data): Workspace {
                    $workspace = new Workspace;
                    $workspace->fill([
                        ...$data,
                        'kind' => WorkspaceKindEnum::Release->value,
                    ]);
                    $workspace->save();

                    return $workspace;
                }),
        ];
    }

    /**
     * @return array<class-string<Widget>|WidgetConfiguration>
     */
    #[Override]
    protected function getHeaderWidgets(): array
    {
        $resource = static::getResource();
        $tiles = [];

        // The status tiles filter the table; a resource swapped in by configuration may not declare them.
        if (is_subclass_of($resource, DeclaresListKit::class)) {
            /** @var class-string<DeclaresListKit&FilamentResource> $resource */
            $tiles = ListKit::headerWidgets($resource);
        }

        return [
            ...$tiles,
            WorkspaceMergeHistoryWidget::class,
        ];
    }
}
