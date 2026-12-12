<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Http\Livewire;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\CreatePageDraftWorkspaceAction;
use Capell\PublishingStudio\Actions\DeletePageDraftAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class WorkspacePageDraftHandler
{
    /**
     * Whether a page created now is staged rather than live: inside an open workspace it is stamped
     * with that workspace and goes live only when the workspace is published, so Core's review check
     * (PageReviewGuard) does not force it to a draft.
     */
    public function stagesNewRecords(): bool
    {
        return WorkspaceContext::currentId() !== null;
    }

    public function saveAsDraft(EditPage $editPage): void
    {
        $editPage->saveAsDraftWithLocation(['location' => 'new']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveAsDraftWithLocation(EditPage $editPage, array $data): void
    {
        $editPage->authorize('update', $editPage->record);

        $user = auth()->user();

        if (! $user instanceof AuthenticatedUser) {
            return;
        }

        $target = match ($data['location']) {
            'new' => $this->createDraftWorkspace($editPage, $user),
            'active' => WorkspaceContext::current(),
            'other' => Workspace::query()->findOrFail($data['workspace_id']),
            default => throw new InvalidArgumentException('Unknown draft location: ' . $data['location']),
        };

        if (! $target instanceof Workspace) {
            return;
        }

        $editPage->authorize('update', $target);

        $this->stageInto($editPage, $target);

        Notification::make('saved-as-draft')
            ->title(__('capell-admin::message.saved_as_draft_in', ['workspace' => $target->name]))
            ->success()
            ->send();

        $editPage->dispatch('workspace-changed', workspaceId: $target->id);
    }

    public function deletePageDraft(EditPage $editPage, int $draftId): void
    {
        $draft = Page::query()->withoutGlobalScopes()->findOrFail($draftId);
        $editPage->authorize('update', $draft);
        $workspaceName = $draft->workspace->name ?? '—';

        DeletePageDraftAction::run($draft);

        Notification::make()
            ->title(__('capell-admin::message.draft_deleted_notification', ['workspace' => $workspaceName]))
            ->success()
            ->send();
    }

    public function countDrafts(Pageable $record): int
    {
        $uuid = $record->getAttribute('uuid');

        if (! is_string($uuid) || $uuid === '') {
            return 0;
        }

        return Page::query()
            ->withoutGlobalScopes()
            ->where('uuid', $uuid)
            ->where('workspace_id', '>', 0)
            ->count();
    }

    public function hasActiveDraft(Pageable $record): bool
    {
        $uuid = $record->getAttribute('uuid');

        if (! is_string($uuid) || $uuid === '') {
            return false;
        }

        // Retained draft rows are history once their workspace reaches a terminal state.
        $activeWorkspaces = Workspace::query()
            ->select('id')
            ->whereNotIn('status', array_map(
                static fn (WorkspaceStatusEnum $status): string => $status->value,
                array_filter(WorkspaceStatusEnum::cases(), static fn (WorkspaceStatusEnum $status): bool => $status->isTerminal()),
            ));

        return Page::query()
            ->withoutGlobalScopes()
            ->where('uuid', $uuid)
            ->whereIn('workspace_id', $activeWorkspaces)
            ->exists();
    }

    public function redirectToLive(EditPage $editPage): void
    {
        $editPage->redirect(
            $editPage::getResource()::getUrl('edit', ['record' => $editPage->record->getKey()]),
            navigate: false,
        );
    }

    /**
     * Stages the editor's changes for review and, when asked, submits them.
     *
     * On a page visitors see, the changes go into a copy in a review workspace
     * (the one already holding this page's changes when this person can still
     * edit it, otherwise a new one) and the editor opens that copy; the page
     * and its translations stay as they are. On a staged copy, the copy is
     * saved where it is. Anyone who can update the page may stage and submit
     * its changes, as anyone who can edit a page may submit it for review; only
     * someone who may publish the page can approve and publish them.
     */
    public function stageForReview(EditPage $editPage, bool $submit = false): bool
    {
        $record = $editPage->record;
        $editPage->authorize('update', $record);

        $user = auth()->user();

        if (! $user instanceof AuthenticatedUser) {
            return false;
        }

        if ($this->workspaceIdOf($record) > 0) {
            return $this->stageStagedCopy($editPage, $user, $submit);
        }

        $workspace = $this->reviewWorkspaceFor($record, $user);

        if (! $workspace instanceof Workspace) {
            return false;
        }

        $draft = DB::transaction(function () use ($editPage, $workspace, $user, $submit): Page {
            if (! $workspace->exists) {
                $workspace->save();
            }

            $draft = $this->stageInto($editPage, $workspace);

            if ($submit) {
                Gate::forUser($user)->authorize('submitForApproval', $workspace);
                $workspace->submitForApproval($user);
            }

            return $draft;
        });

        if (! $submit) {
            Notification::make('page-changes-staged')
                ->title(__('capell-publishing-studio::review.notifications.staged'))
                ->body(__('capell-publishing-studio::review.notifications.staged_body'))
                ->success()
                ->send();
        }

        $editPage->redirect(
            $editPage::getResource()::getUrl('edit', ['record' => $draft->getKey()]),
            navigate: false,
        );

        return true;
    }

    /**
     * A staged copy can change only while its workspace is open and this person
     * can use that workspace. In review, approved or published, it is frozen,
     * so what a reviewer approved is what goes live.
     */
    public function canSaveRecord(Model $record): bool
    {
        if ($this->workspaceIdOf($record) === 0) {
            return true;
        }

        $user = auth()->user();
        $workspace = Workspace::query()->find($this->workspaceIdOf($record));

        if (! $user instanceof AuthenticatedUser
            || ! $workspace instanceof Workspace
            || ! $workspace->isEditable()
            || ! WorkspaceAccess::actorCanUseWorkspace($user, $workspace)) {
            return false;
        }

        // A single-page review is open to the page's own editors (see the
        // workspace policy); any other workspace needs its own update permission.
        return $workspace->kind === WorkspaceKindEnum::SinglePageDraft
            ? Gate::forUser($user)->allows('view', $workspace)
            : Gate::forUser($user)->allows('update', $workspace);
    }

    /**
     * Runs the callback in a staged copy's workspace, where its translations and
     * addresses are, so the editor reads and saves the copy's own rows.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function runInRecordContext(Model $record, callable $callback): mixed
    {
        return $this->runInWorkspace($this->workspaceIdOf($record), $callback);
    }

    /**
     * Runs the callback that loads the record an editor URL names in that
     * record's workspace, so a staged copy is found: outside its workspace the
     * workspace scope hides it. Someone who may not use the workspace gets the
     * live-only lookup, which does not find it.
     *
     * @template TReturn
     *
     * @param  class-string<Model>  $modelClass
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function runForRecordKey(string $modelClass, int|string $key, callable $callback): mixed
    {
        $model = new $modelClass;

        if ($model->getRouteKeyName() !== $model->getKeyName() || ! WorkspaceRegistry::isRegistered($modelClass)) {
            return $callback();
        }

        $workspaceId = $modelClass::query()
            ->withoutGlobalScopes()
            ->whereKey($key)
            ->value('workspace_id');

        return $this->runInWorkspace(is_numeric($workspaceId) ? (int) $workspaceId : 0, $callback);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function runInWorkspace(int $workspaceId, callable $callback): mixed
    {
        if ($workspaceId === 0 || WorkspaceContext::currentId() === $workspaceId) {
            return $callback();
        }

        $user = auth()->user();
        $workspace = Workspace::query()->find($workspaceId);

        if (! $user instanceof AuthenticatedUser
            || ! $workspace instanceof Workspace
            || ! WorkspaceAccess::actorCanUseWorkspace($user, $workspace)) {
            return $callback();
        }

        return WorkspaceContext::runWith($workspace, $callback);
    }

    private function stageStagedCopy(EditPage $editPage, AuthenticatedUser $user, bool $submit): bool
    {
        $workspace = Workspace::query()->find($this->workspaceIdOf($editPage->record));

        if (! $workspace instanceof Workspace || ! $this->canSaveRecord($editPage->record)) {
            return false;
        }

        // Only a single-page review is staged and submitted from the page
        // editor; a wider workspace goes to review as a whole, from Publishing Studio.
        if ($workspace->kind !== WorkspaceKindEnum::SinglePageDraft) {
            Notification::make('page-changes-in-wider-workspace')
                ->title(__('capell-publishing-studio::review.notifications.wider_workspace'))
                ->body(__('capell-publishing-studio::review.notifications.wider_workspace_body', ['workspace' => $workspace->name]))
                ->warning()
                ->persistent()
                ->send();

            return false;
        }

        if ($submit) {
            Gate::forUser($user)->authorize('submitForApproval', $workspace);
        }

        return DB::transaction(function () use ($editPage, $workspace, $user, $submit): bool {
            if (! $editPage->saveFormOnly()) {
                return false;
            }

            $live = $this->liveCounterpart($editPage->record);

            if ($live instanceof Page) {
                AnchorStagedPageContentAction::run($live, $editPage->record, $workspace);
            }

            if ($submit && $workspace->status === WorkspaceStatusEnum::Open) {
                $workspace->submitForApproval($user);
            }

            return true;
        });
    }

    /**
     * The workspace a page's changes are staged in for review: the one that
     * already holds a copy of the page, while it is open and this person can use
     * it, otherwise a new one (unsaved until the changes are staged). A page
     * whose copy is in review, approved or out of reach stages nothing.
     */
    private function reviewWorkspaceFor(Page $page, AuthenticatedUser $user): ?Workspace
    {
        $this->releaseEndedClaims($page);

        $shadowingId = Page::query()
            ->withoutGlobalScopes()
            ->whereKey($page->getKey())
            ->where('workspace_id', 0)
            ->value('shadowed_by_workspace_id');

        $shadowingId = is_numeric($shadowingId) ? (int) $shadowingId : 0;

        $otherClaim = $this->rowClaimedByAnotherWorkspace($page, $shadowingId);

        if ($shadowingId === 0 && $otherClaim === null) {
            return CreatePageDraftWorkspaceAction::make()->build($page, $user, requiredApprovalLevels: 1);
        }

        $workspace = Workspace::query()->find($otherClaim ?? $shadowingId);

        // Only a workspace holding this page alone: staging into a wider one
        // would let its review and publish carry changes this person cannot see.
        // A translation or address another workspace is already changing is
        // left to that workspace.
        if ($otherClaim === null
            && $workspace instanceof Workspace
            && $workspace->kind === WorkspaceKindEnum::SinglePageDraft
            && $workspace->isEditable()
            && WorkspaceAccess::actorCanUseWorkspace($user, $workspace)) {
            return $workspace;
        }

        Notification::make('page-changes-already-staged')
            ->title(__('capell-publishing-studio::review.notifications.already_staged'))
            ->body(__('capell-publishing-studio::review.notifications.already_staged_body', [
                'workspace' => $workspace instanceof Workspace ? $workspace->name : '',
            ]))
            ->warning()
            ->persistent()
            ->send();

        return null;
    }

    /**
     * A mark left on the page, its translations or its addresses by a workspace
     * that was deleted, published or abandoned claims them for a review that
     * can never happen, so it is released instead of blocking this one.
     */
    private function releaseEndedClaims(Page $page): void
    {
        $activeWorkspaces = Workspace::query()
            ->select('id')
            ->whereNotIn('status', [WorkspaceStatusEnum::Published->value, WorkspaceStatusEnum::Abandoned->value]);

        $owners = [
            [Page::class, null, 'id'],
            [Translation::class, 'translatable_type', 'translatable_id'],
            [PageUrl::class, 'pageable_type', 'pageable_id'],
        ];

        foreach ($owners as [$modelClass, $typeColumn, $idColumn]) {
            $query = $modelClass::query()
                ->withoutGlobalScopes()
                ->where($idColumn, $page->getKey())
                ->where('workspace_id', 0)
                ->where('shadowed_by_workspace_id', '!=', 0)
                ->whereNotIn('shadowed_by_workspace_id', $activeWorkspaces);

            if ($typeColumn !== null) {
                $query->where($typeColumn, $page->getMorphClass());
            }

            $query->toBase()->update(['shadowed_by_workspace_id' => 0]);
        }
    }

    /**
     * Another workspace than this one already changing one of the page's live
     * translations or addresses, if any.
     */
    private function rowClaimedByAnotherWorkspace(Page $page, int $workspaceId): ?int
    {
        foreach ([[Translation::class, 'translatable_type', 'translatable_id'], [PageUrl::class, 'pageable_type', 'pageable_id']] as [$modelClass, $typeColumn, $idColumn]) {
            $claim = $modelClass::query()
                ->withoutGlobalScopes()
                ->where($typeColumn, $page->getMorphClass())
                ->where($idColumn, $page->getKey())
                ->where('workspace_id', 0)
                ->whereNull('deleted_at')
                ->whereNotIn('shadowed_by_workspace_id', [0, $workspaceId])
                ->value('shadowed_by_workspace_id');

            if (is_numeric($claim)) {
                return (int) $claim;
            }
        }

        return null;
    }

    /**
     * Saves the editor's form into the workspace's copy of the page, leaving the
     * live page and its translations as they are, and gives the copy its own
     * translations so its editor can open and save it.
     */
    private function stageInto(EditPage $editPage, Workspace $workspace): Page
    {
        $editPage->stripCountAttributes($editPage->record);

        // The save below runs its after-save hooks against the page held by
        // the editor. Copy-on-write would shadow the live row mid-save and
        // leave the editor holding a row the workspace can no longer see, so
        // the editor holds the workspace's own copy while it saves. It is
        // handed back afterwards because the caller finishes its own work in
        // the live context, where the editor's page is the live row.
        $liveRecord = $editPage->record;
        $draft = $this->draftFor($liveRecord, $workspace);
        $editPage->record = $draft;

        try {
            WorkspaceContext::runWith($workspace, function () use ($editPage): void {
                $editPage->save(shouldRedirect: false, shouldSendSavedNotification: false);
            });
        } finally {
            $editPage->record = $liveRecord;
        }

        if ($draft !== $liveRecord) {
            AnchorStagedPageContentAction::run($liveRecord, $draft, $workspace);
        }

        return $draft;
    }

    private function liveCounterpart(Page $copy): ?Page
    {
        if (blank($copy->uuid)) {
            return null;
        }

        return Page::query()
            ->withoutGlobalScopes()
            ->where('uuid', $copy->uuid)
            ->where('workspace_id', 0)
            ->whereNull('deleted_at')
            ->first();
    }

    private function workspaceIdOf(Model $record): int
    {
        $workspaceId = $record->getAttributes()['workspace_id'] ?? 0;

        return is_numeric($workspaceId) ? (int) $workspaceId : 0;
    }

    private function draftFor(Page $record, Workspace $workspace): Page
    {
        if (blank($record->uuid)) {
            return $record;
        }

        $draft = Page::query()
            ->withoutGlobalScopes()
            ->where('uuid', $record->uuid)
            ->where('workspace_id', $workspace->id)
            ->first();

        if ($draft instanceof Page) {
            return $draft;
        }

        $live = Page::query()
            ->withoutGlobalScopes()
            ->whereKey($record->getKey())
            ->where('workspace_id', 0)
            ->first();

        if (! $live instanceof Page) {
            return $record;
        }

        $clone = (new CopyOnWriteAction)->cloneForEdit($live, $workspace);

        return $clone instanceof Page ? $clone : $record;
    }

    private function createDraftWorkspace(EditPage $editPage, AuthenticatedUser $user): Workspace
    {
        $editPage->authorize('create', Workspace::class);

        return CreatePageDraftWorkspaceAction::run($editPage->record, $user);
    }
}
