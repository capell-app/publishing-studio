<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\Pages\Pages;

use BackedEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\Activity\ActivityChangeDetailsPresenter;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\BuildPublishingRevisionChangeSetAction;
use Capell\PublishingStudio\Actions\ListPublishingRevisionsAction;
use Capell\PublishingStudio\Actions\RollbackPublishingReleaseAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Models\PublishingRevision;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page as FilamentPage;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Override;
use Throwable;

/**
 * Full-page published revision history for a Page record. Draft copies are
 * deliberately excluded: revisions are immutable publish/restore snapshots.
 *
 * @property Page $record
 */
class PageVersionHistoryPage extends FilamentPage
{
    use InteractsWithRecord;

    public ?int $selectedRevisionId = null;

    protected static ?string $slug = '{record}/history';

    protected static string $resource = PageResource::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'capell-publishing-studio::filament.resources.pages.version-history';

    #[Override]
    public static function getResource(): string
    {
        return AdminSurfaceLookup::resource(ResourceEnum::Page);
    }

    public function mount(string|int $record): void
    {
        $resolvedRecord = $this->resolveRecord($record);

        abort_unless($resolvedRecord instanceof Page, 404);

        $this->record = $resolvedRecord;

        $this->authorizeResourceAccess();

        $first = $this->getRevisions()->first();

        if ($first instanceof PublishingRevision) {
            $this->selectedRevisionId = (int) $first->getKey();
        }
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-admin::button.version_history') . ' — ' . $this->record->name;
    }

    public function selectRevision(int $revisionId): void
    {
        $this->selectedRevisionId = $revisionId;
    }

    /**
     * @return Collection<int, PublishingRevision>
     */
    public function getRevisions(): Collection
    {
        return ListPublishingRevisionsAction::run($this->record);
    }

    public function getSelectedRevision(): ?PublishingRevision
    {
        if ($this->selectedRevisionId === null) {
            return null;
        }

        return $this->getRevisions()
            ->first(fn (PublishingRevision $revision): bool => (int) $revision->getKey() === $this->selectedRevisionId);
    }

    public function canRollbackSelectedRelease(): bool
    {
        $user = auth()->user();
        $target = $this->getSelectedRevision()?->publishedVersion;

        return $user instanceof Authenticatable
            && $user instanceof Authorizable
            && $user->can(PublishingStudioPermission::RollbackWorkspace->value)
            && $target !== null
            && $target->published_at !== null
            && ! $target->is_live;
    }

    #[Override]
    protected function getActions(): array
    {
        return [
            Action::make('rollbackRelease')
                ->label(fn (): string => __('capell-publishing-studio::workspace.revisions.rollback_release_action'))
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading(fn (): string => __('capell-publishing-studio::workspace.revisions.rollback_release_heading', [
                    'version' => $this->getSelectedRevision()->publishedVersion->number ?? '',
                ]))
                ->modalDescription(__('capell-publishing-studio::workspace.revisions.rollback_release_description'))
                ->modalSubmitActionLabel(__('capell-publishing-studio::workspace.revisions.rollback_release_confirm'))
                ->authorize(fn (): bool => $this->canRollbackSelectedRelease())
                ->visible(fn (): bool => $this->canRollbackSelectedRelease())
                ->action(function (): void {
                    $revision = $this->getSelectedRevision();

                    if (! $revision instanceof PublishingRevision) {
                        return;
                    }

                    try {
                        RollbackPublishingReleaseAction::run($revision, auth()->user());
                    } catch (Throwable $throwable) {
                        Notification::make()
                            ->title(__('capell-publishing-studio::workspace.revisions.rollback_release_failed'))
                            ->body($throwable->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('capell-publishing-studio::workspace.revisions.rollback_release_success'))
                        ->success()
                        ->send();
                }),
            Action::make('back')
                ->label(__('capell-admin::button.edit_page'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(fn (): string => static::getResource()::getUrl('edit', ['record' => $this->record])),
        ];
    }

    #[Override]
    protected function getViewData(): array
    {
        $selectedRevision = $this->getSelectedRevision();

        $changeSet = $selectedRevision instanceof PublishingRevision
            ? BuildPublishingRevisionChangeSetAction::run($selectedRevision)
            : null;

        return [
            'revisions' => $this->getRevisions(),
            'fieldDiffs' => $changeSet === null
                ? []
                : resolve(ActivityChangeDetailsPresenter::class)->fields($changeSet),
            'changeSet' => $changeSet,
            'selectedRevision' => $selectedRevision,
        ];
    }
}
