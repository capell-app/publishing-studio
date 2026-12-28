<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages;

use BackedEnum;
use Capell\Admin\Filament\Actions\EditAction;
use Capell\Core\Facades\CapellCore;
use Capell\PublishingStudio\Actions\GenerateWorkspacePreviewUrlAction;
use Capell\PublishingStudio\Checks\PublishCheckPipeline;
use Capell\PublishingStudio\Checks\PublishCheckResult;
use Capell\PublishingStudio\Checks\PublishCheckSeverity;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\ApproveAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\PreviewAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\PublishAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\RequestChangesAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\SignOffsAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\SubmitForApprovalAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Services\WorkspaceDiffService;
use Filament\Actions\Action;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Override;
use RuntimeException;

/**
 * Side-by-side comparison of every workspace-scoped record against live.
 * Reuses {@see WorkspaceDiffService::diff()} for attribute pairs and
 * {@see WorkspaceDiffService::renderHtmlDiff()} (powered by jfcherng/php-diff)
 * for any diff whose before/after both look like multi-line or long text.
 */
class CompareVersionPage extends Page
{
    use InteractsWithRecord;

    protected static ?string $slug = '{record}/compare';

    protected static string $resource = WorkspaceResource::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'capell-publishing-studio::components.pages.publishing-studio.compare';

    public function mount(string|int $record): void
    {
        $this->record = $this->resolveRecord($record);

        $this->authorizeResourceAccess();
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-admin::workspace.compare.title', ['workspace' => $this->getWorkspace()->name]);
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getWorkspace(): Workspace
    {
        $workspace = $this->getRecord();

        throw_unless($workspace instanceof Workspace, RuntimeException::class, 'Compare page resolved a non-Workspace record.');

        return $workspace;
    }

    /**
     * @return Collection<array-key, mixed>
     */
    public function getDiffs(): Collection
    {
        return (new WorkspaceDiffService)->diffTree($this->getWorkspace());
    }

    public function renderHtmlDiff(mixed $before, mixed $after): string
    {
        return (new WorkspaceDiffService)->renderHtmlDiff($before, $after);
    }

    /**
     * Long / multi-line strings get rendered through the HTML differ;
     * everything else is shown as plain before/after cells. Keeps the
     * side-by-side table lightweight when values are short.
     */
    public function isLongText(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        return str_contains($value, "\n") || strlen($value) > 120;
    }

    /**
     * @return array<int, PublishCheckResult>
     */
    public function getCheckResults(): array
    {
        return resolve(PublishCheckPipeline::class)->run($this->getWorkspace());
    }

    public function checkSeverityColor(PublishCheckSeverity $severity): string
    {
        return match ($severity) {
            PublishCheckSeverity::Error => 'danger',
            PublishCheckSeverity::Warn => 'warning',
            PublishCheckSeverity::Info => 'info',
        };
    }

    /**
     * What the Workspaces list offers on each row, for whoever comes straight here, such as from a finished
     * import. Each action asks the same workspace rights as it does in the list.
     *
     * @return array<int, Action>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        $actions = [
            EditAction::make()
                ->schema(static fn (Schema $schema): Schema => WorkspaceResource::form($schema))
                ->modalWidth(Width::ScreenLarge)
                ->slideOver()
                ->color('gray'),
            // The link is made on the click. As an address it would be made anew each time the screen is drawn.
            PreviewAction::make()
                ->visible(static fn (Workspace $record): bool => $record->isPreviewable() && CapellCore::isPackageAvailable('capell-app/frontend'))
                ->url(null)
                ->openUrlInNewTab(false)
                ->action(static fn (Workspace $record): mixed => redirect()->away(GenerateWorkspacePreviewUrlAction::run($record))),
            SubmitForApprovalAction::make(),
            ApproveAction::make(),
            SignOffsAction::make(),
            RequestChangesAction::make(),
            PublishAction::make(),
        ];

        return array_map(fn (Action $action): Action => $action->record(fn (): Workspace => $this->getWorkspace()), $actions);
    }

    #[Override]
    protected function getViewData(): array
    {
        return [
            'diffs' => $this->getDiffs(),
            'workspace' => $this->getWorkspace(),
            'checkResults' => $this->getCheckResults(),
        ];
    }
}
