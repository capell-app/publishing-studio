<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\Pages\Pages;

use BackedEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\Activity\ActivityChangeDetailsPresenter;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\BuildPublishingRevisionChangeSetAction;
use Capell\PublishingStudio\Actions\ListPublishingRevisionsAction;
use Capell\PublishingStudio\Actions\RollbackPublishingReleaseAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordSites;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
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

    /** @var array<int, RecordSites> by the release that going back leads to */
    private array $changedSites = [];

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
        return $this->mayGoBackTo($this->releaseBehind(undo: false));
    }

    /** Only the page's first release: any other is undone by rolling back to the one before it. */
    public function canUndoSelectedRelease(): bool
    {
        return $this->mayGoBackTo($this->releaseBehind(undo: true));
    }

    /** Says why neither button is there when it would change sites where this person may not roll back. */
    public function siteRefusal(): ?string
    {
        $target = $this->releaseBehind(undo: false) ?? $this->releaseBehind(undo: true);

        return ! $target instanceof Version || $this->mayGoBackTo($target)
            ? null
            : (string) __('capell-publishing-studio::workspace.revisions.rollback_release_sites_forbidden');
    }

    /** Says that a first release cannot be undone, or how to, when no button does. */
    public function firstReleaseNotice(): ?string
    {
        $selected = $this->getSelectedRevision();

        if (! $selected instanceof PublishingRevision || $selected->publishedVersion === null || ! RollbackPublishingReleaseAction::isFirstRelease($selected)) {
            return null;
        }

        return match (true) {
            // After undoing it, the page is already as it was before its first release.
            ! $selected->publishedVersion->is_live && Version::query()->where('is_live', true)->max('number') < $selected->publishedVersion->number => null,
            ! $selected->publishedVersion->is_live => (string) __('capell-publishing-studio::workspace.revisions.first_release'),
            default => RollbackPublishingReleaseAction::undoRefusal($selected),
        };
    }

    #[Override]
    protected function getActions(): array
    {
        return [
            $this->goBackAction('rollbackRelease', undo: false)
                ->label(__('capell-publishing-studio::workspace.revisions.rollback_release_action'))
                ->modalHeading(fn (): string => __('capell-publishing-studio::workspace.revisions.rollback_release_heading', [
                    'version' => $this->getSelectedRevision()->publishedVersion->number ?? '',
                ]))
                ->modalSubmitActionLabel(__('capell-publishing-studio::workspace.revisions.rollback_release_confirm'))
                ->authorize(fn (): bool => $this->canRollbackSelectedRelease())
                ->visible(fn (): bool => $this->canRollbackSelectedRelease()),
            $this->goBackAction('undoRelease', undo: true)
                ->label(__('capell-publishing-studio::workspace.revisions.undo_release_action'))
                ->modalHeading(fn (): string => __('capell-publishing-studio::workspace.revisions.undo_release_heading', [
                    'version' => $this->getSelectedRevision()->publishedVersion->number ?? '',
                ]))
                ->modalSubmitActionLabel(__('capell-publishing-studio::workspace.revisions.undo_release_action'))
                ->authorize(fn (): bool => $this->canUndoSelectedRelease())
                ->visible(fn (): bool => $this->canUndoSelectedRelease()),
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

    private function mayRollBack(): bool
    {
        $user = auth()->user();

        return $user instanceof Authenticatable
            && $user instanceof Authorizable
            && CapellAbility::allowsFor($user, PublishingStudioPermission::RollbackWorkspace->value);
    }

    /** The release that a button leads to, for somebody who may roll back at all. */
    private function releaseBehind(bool $undo): ?Version
    {
        $selected = $this->mayRollBack() ? $this->getSelectedRevision() : null;

        return match (true) {
            ! $selected instanceof PublishingRevision => null,
            $undo => RollbackPublishingReleaseAction::targetForUndo($selected),
            default => RollbackPublishingReleaseAction::targetFor($selected),
        };
    }

    private function mayGoBackTo(?Version $target): bool
    {
        $user = auth()->user();

        return $target instanceof Version
            && $user instanceof Authenticatable
            && WorkspaceAccess::actorMayRollBackOn($user, fn (): RecordSites => $this->sitesChangedBy($target));
    }

    private function sitesChangedBy(Version $target): RecordSites
    {
        return $this->changedSites[$target->id] ??= (new Rollback)->sitesChangedBy($target);
    }

    private function goBackDescription(bool $undo): string
    {
        $target = $this->releaseBehind($undo);
        $sites = $target instanceof Version ? RollbackPublishingReleaseAction::siteNotice($this->sitesChangedBy($target), RecordKeys::int($this->record->site_id)) : null;
        $savedSince = $target instanceof Version ? RollbackPublishingReleaseAction::savedSinceNotice($target) : null;

        return trim(__('capell-publishing-studio::workspace.revisions.rollback_release_description') . ' ' . implode(' ', array_filter([$savedSince, $sites])));
    }

    private function goBackAction(string $name, bool $undo): Action
    {
        return Action::make($name)
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(fn (): string => $this->goBackDescription($undo))
            ->fillForm(static fn (): array => ['live_release' => Version::currentLive()?->id])
            ->schema([Hidden::make('live_release')])
            ->action(function (array $data) use ($undo): void {
                $revision = $this->getSelectedRevision();

                if (! $revision instanceof PublishingRevision) {
                    return;
                }

                try {
                    RollbackPublishingReleaseAction::run($revision, auth()->user(), undo: $undo, liveWhenAsked: RecordKeys::int($data['live_release'] ?? null));
                } catch (Throwable $throwable) {
                    Notification::make()
                        ->title(__('capell-publishing-studio::workspace.revisions.rollback_release_failed'))
                        ->body(FailureReason::of($throwable)->toHtml())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('capell-publishing-studio::workspace.revisions.rollback_release_success'))
                    ->success()
                    ->send();
            });
    }
}
