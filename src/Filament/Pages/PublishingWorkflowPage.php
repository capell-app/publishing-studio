<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Pages;

use BackedEnum;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\PublishingStudio\Actions\Workflow\BuildPublishingWorkflowCommandCenterAction;
use Capell\PublishingStudio\Data\Workflow\PublishingWorkflowPanelData;
use Capell\PublishingStudio\Filament\Clusters\PublishingStudioCluster;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Route;
use Override;

class PublishingWorkflowPage extends Page
{
    use HasCapellPageShield;

    protected static ?string $cluster = PublishingStudioCluster::class;

    protected static bool $shouldRegisterNavigation = true;

    protected static ?string $slug = 'publishing-workflow';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::DocumentCheck;

    protected static ?int $navigationSort = 0;

    protected string $view = 'capell-publishing-studio::filament.pages.publishing-workflow';

    #[Override]
    public static function canAccess(): bool
    {
        return PublishingStudioSettings::workspacesEnabled()
            && Route::has(static::getRouteName())
            && WorkspaceSchema::isReady()
            && parent::canAccess();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-publishing-studio::workflow.navigation.label');
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-publishing-studio::workflow.subheading');
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-publishing-studio::workflow.title');
    }

    /**
     * @return list<PublishingWorkflowPanelData>
     */
    public function panels(): array
    {
        return BuildPublishingWorkflowCommandCenterAction::run(auth()->user());
    }
}
