<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Http\Livewire;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\CreatePageDraftWorkspaceAction;
use Capell\PublishingStudio\Actions\DeletePageDraftAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class WorkspacePageDraftHandler
{
    /**
     * Only a page's copy in a workspace is changed there. Changes to a page visitors see are kept in its own draft,
     * also while a copy waits: saving the page's words over that copy would undo what the copy changes.
     */
    public function stagesChangesTo(Model $record): bool
    {
        return $this->workspaceIdOf($record) > 0;
    }

    /**
     * Whether a page created now is staged rather than live: inside an open workspace it is stamped
     * with that workspace and goes live only when the workspace is published, so Core's review check
     * (PageReviewGuard) does not force it to a draft.
     */
    public function stagesNewRecords(): bool
    {
        return WorkspaceContext::currentId() !== null;
    }

    /**
     * The workspace this person has open in preview, when they can save this page into it. Null for anything that would
     * be refused there: an article, a page another workspace holds, or a workspace that is in review or not theirs.
     *
     * @return array{id: int, name: string}|null
     */
    public function openWorkspaceFor(Model $record): ?array
    {
        if (! $record instanceof Page || $this->workspaceIdOf($record) > 0 || ! WorkspaceSchema::isShown()) {
            return null;
        }

        $workspace = resolve(ResolveWorkspaceContext::class)->openIn(request());

        if (! $workspace instanceof Workspace
            || $workspace->status !== WorkspaceStatusEnum::Open
            || auth()->user()?->can('update', $workspace) !== true
            || $this->workspaceHolding($record, $workspace->id) !== null) {
            return null;
        }

        return ['id' => $workspace->id, 'name' => (string) $workspace->name];
    }

    /** The unfinished workspace, other than this one, that already changes the page, its translations or its addresses. */
    public function workspaceHolding(Page $page, int $exceptId = 0): ?int
    {
        $shadowingId = $this->shadowingWorkspaceId($page);

        return in_array($shadowingId, [0, $exceptId], true) || ! $this->unfinishedWorkspaces()->whereKey($shadowingId)->exists()
            ? $this->rowClaimedByAnotherWorkspace($page, $exceptId)
            : $shadowingId;
    }

    public function saveAsDraft(EditPage $editPage): void
    {
        $editPage->saveAsDraftWithLocation(['location' => 'new']);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws Halt when nothing is saved, so the editor keeps this person's autosaved changes
     */
    public function saveAsDraftWithLocation(EditPage $editPage, array $data): void
    {
        $editPage->authorize('update', $editPage->record);

        $user = auth()->user();

        if (! $user instanceof AuthenticatedUser) {
            return;
        }

        $target = match ($data['location']) {
            'new' => $this->newDraftWorkspace($editPage, $user),
            'other' => Workspace::query()->findOrFail($data['workspace_id']),
            default => throw new InvalidArgumentException('Unknown draft location: ' . $data['location']),
        };

        throw_unless($target instanceof Workspace, Halt::class);

        $this->refuseWhenHeldElsewhere($editPage->record, $target);
        $this->refuseOverWordsNotShown($editPage, $target);

        // One step, so a new workspace goes again when the page cannot be saved into it.
        DB::transaction(function () use ($editPage, $target): void {
            if (! $target->exists) {
                $target->save();
            }

            $editPage->authorize('update', $target);
            $this->stageInto($editPage, $target);
        });

        $this->rememberSavedFromTab($editPage, $target);

        Notification::make('saved-as-draft')
            ->title(__('capell-admin::message.saved_as_draft_in', ['workspace' => e($target->name)]))
            ->success()
            ->send();

        $editPage->dispatch('workspace-changed', workspaceId: $target->id);
    }

    public function deletePageDraft(EditPage $editPage, int $draftId): void
    {
        $draft = Page::query()->withoutGlobalScopes()->findOrFail($draftId);
        $editPage->authorize('update', $draft);
        // The same rule as saving: the workspace is open, and this person may use it.
        abort_unless($this->canSaveRecord($draft), 403);
        $workspaceName = $draft->workspace->name ?? '—';

        DeletePageDraftAction::run($draft);

        Notification::make()
            ->title(__('capell-admin::message.draft_deleted_notification', ['workspace' => e($workspaceName)]))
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
     * Saves the copy of a page that is open in the editor and, when asked, submits it for review. Anyone who can
     * update the page may do so; only someone who may publish it can approve and publish the copy. Any other page
     * stays as it is: its changes are kept in its own draft.
     */
    public function stageForReview(EditPage $editPage, bool $submit = false): bool
    {
        $record = $editPage->record;
        $editPage->authorize('update', $record);

        $user = auth()->user();

        return $user instanceof AuthenticatedUser
            && $this->workspaceIdOf($record) > 0
            && $this->stageStagedCopy($editPage, $user, $submit);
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
     * A page, its translations and its addresses can be changed in one workspace at a time, so
     * saving to a second one is refused and the first one is named.
     *
     * @throws Halt
     */
    public function refuseWhenHeldElsewhere(Page $page, Workspace $target): void
    {
        $this->releaseEndedClaims($page);

        $holderId = $this->workspaceHolding($page, $target->exists ? $target->id : 0);

        if ($holderId === null) {
            return;
        }

        Notification::make('page-changes-in-another-workspace')
            ->title(__('capell-publishing-studio::review.notifications.in_another_workspace'))
            ->body(__('capell-publishing-studio::review.notifications.in_another_workspace_body', [
                'workspace' => Workspace::query()->find($holderId)->name ?? '',
            ]))
            ->warning()
            ->persistent()
            ->send();

        throw new Halt;
    }

    /**
     * The form shows the live page. Where the workspace already says something else, saving the whole form there would
     * put the live words back over it. This tab may go on saving over what it saved there itself, as long as nobody
     * changed it since and the form still shows the pictures it added; anybody else is sent to the page in the workspace.
     *
     * @throws Halt
     */
    private function refuseOverWordsNotShown(EditPage $editPage, Workspace $target): void
    {
        $page = $editPage->record;
        $copy = $this->copyIn($page, $target);

        // Somebody who may not use the workspace is refused by the save itself, and is not told what is in it.
        if (! $copy instanceof Page || auth()->user()?->can('update', $target) !== true) {
            return;
        }

        $there = $this->wordsOf($copy, $page);

        $isOwnSave = session()->get($this->savedFromTab($editPage, $target)) === $this->fingerprint($there)
            && $this->showsPictures($editPage, $there['pictures']);

        if ($isOwnSave || ! $this->saysSomethingElse($there, $page)) {
            return;
        }

        Notification::make('page-has-words-in-this-workspace')
            ->title(__('capell-publishing-studio::review.notifications.words_in_this_workspace', ['workspace' => $target->name]))
            ->body(__('capell-publishing-studio::review.notifications.words_in_this_workspace_body'))
            ->actions([
                Action::make('openInWorkspace')
                    ->label(__('capell-publishing-studio::review.notifications.open_in_workspace'))
                    ->url($editPage::getResource()::getUrl('edit', ['record' => $copy->getKey()]))
                    ->openUrlInNewTab(),
            ])
            ->warning()
            ->persistent()
            ->send();

        throw new Halt;
    }

    /** Remembers what this tab saved there, so its next save knows its own words from somebody else's. */
    private function rememberSavedFromTab(EditPage $editPage, Workspace $target): void
    {
        $copy = $this->copyIn($editPage->record, $target);

        if ($copy instanceof Page) {
            session()->put($this->savedFromTab($editPage, $target), $this->fingerprint($this->wordsOf($copy, $editPage->record)));
        }
    }

    private function savedFromTab(EditPage $editPage, Workspace $target): string
    {
        return 'capell-publishing-studio.saved-from-tab.' . $editPage->getId() . '.' . $target->id;
    }

    /** @param  array{page: array<string, mixed>, pictures: list<string>, words: array<int, array<string, mixed>>}  $words */
    private function fingerprint(array $words): string
    {
        return hash('sha256', serialize($words));
    }

    /** @param  array{page: array<string, mixed>, pictures: list<string>, words: array<int, array<string, mixed>>}  $there */
    private function saysSomethingElse(array $there, Page $page): bool
    {
        $live = Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->first();

        if (! $live instanceof Page) {
            return true;
        }

        $here = $this->wordsOf($live, $page);

        // A language that has no row of its own in the workspace is the live one there. A picture is only there when somebody
        // added it there: the live ones are not copied.
        return $there['page'] !== $here['page']
            || $there['pictures'] !== []
            || array_any($there['words'], static fn (array $said, int $languageId): bool => $said !== ($here['words'][$languageId] ?? []));
    }

    private function copyIn(Page $page, Workspace $workspace): ?Page
    {
        return ! $workspace->exists || blank($page->uuid)
            ? null
            : Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', $workspace->id)->first();
    }

    /**
     * What the form of a page saves: its own fields, its pictures and the words of each language, for the live row or its copy.
     *
     * @return array{page: array<string, mixed>, pictures: list<string>, words: array<int, array<string, mixed>>}
     */
    private function wordsOf(Page $row, Page $live): array
    {
        $words = Translation::query()->withoutGlobalScopes()
            ->where('translatable_type', $live->getMorphClass())
            ->whereIn('translatable_id', [$row->getKey(), $live->getKey()])
            ->where('workspace_id', $this->workspaceIdOf($row))
            ->orderBy('id')
            ->get()
            // A language that was taken out counts only where it was not written again.
            ->sortBy(static fn (Translation $translation): int => $translation->getAttributes()['deleted_at'] === null ? 1 : 0)
            ->mapWithKeys(static fn (Translation $translation): array => [$translation->language_id => [
                ...Arr::only($translation->getAttributes(), ['title', 'content', 'meta']),
                'taken_out' => $translation->getAttributes()['deleted_at'] !== null,
            ]])
            ->sortKeys()
            ->all();

        return [
            'page' => Arr::only($row->getAttributes(), ['name', 'parent_id', 'layout_id', 'blueprint_id', 'meta', 'admin', 'content_structure_override', 'visible_from', 'visible_until']),
            'pictures' => $this->picturesOf($row, $live),
            'words' => $words,
        ];
    }

    /**
     * After a save into the workspace the form can show the live picture again. Its next save would then remove the one
     * that was added there, also for the person who added it.
     *
     * @param  list<string>  $pictures
     */
    private function showsPictures(EditPage $editPage, array $pictures): bool
    {
        $form = strtolower((string) json_encode($editPage->data, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return array_all($pictures, static fn (string $uuid): bool => str_contains($form, strtolower($uuid)));
    }

    /**
     * A picture added in the form of the live page hangs off that page, and one added in the copy off the copy.
     *
     * @return list<string>
     */
    private function picturesOf(Page $row, Page $live): array
    {
        return array_values(Media::query()->withoutGlobalScopes()
            ->where('model_type', $live->getMorphClass())
            ->whereIn('model_id', [$row->getKey(), $live->getKey()])
            ->where('workspace_id', $this->workspaceIdOf($row))
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get()
            ->map(static fn (Media $picture): string => (string) $picture->uuid)
            ->all());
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
                ->body(__('capell-publishing-studio::review.notifications.wider_workspace_body', ['workspace' => e($workspace->name)]))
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

    private function shadowingWorkspaceId(Page $page): int
    {
        $shadowingId = Page::query()
            ->withoutGlobalScopes()
            ->whereKey($page->getKey())
            ->where('workspace_id', 0)
            ->value('shadowed_by_workspace_id');

        return is_numeric($shadowingId) ? (int) $shadowingId : 0;
    }

    /**
     * A mark left on the page, its translations or its addresses by a workspace
     * that was deleted, published or abandoned claims them for a review that
     * can never happen, so it is released instead of blocking this one.
     */
    private function releaseEndedClaims(Page $page): void
    {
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
                ->whereNotIn('shadowed_by_workspace_id', $this->unfinishedWorkspaces());

            if ($typeColumn !== null) {
                $query->where($typeColumn, $page->getMorphClass());
            }

            $query->toBase()->update(['shadowed_by_workspace_id' => 0]);
        }
    }

    /** @return Builder<Workspace> */
    private function unfinishedWorkspaces(): Builder
    {
        return Workspace::query()
            ->select('id')
            ->whereNotIn('status', [WorkspaceStatusEnum::Published->value, WorkspaceStatusEnum::Abandoned->value]);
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
                ->whereIn('shadowed_by_workspace_id', $this->unfinishedWorkspaces())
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
     *
     * @throws Halt when the editor refused to save, so nothing is staged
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
            $saved = WorkspaceContext::runWith($workspace, static fn (): bool => $editPage->saveFormOnly());
        } finally {
            $editPage->record = $liveRecord;
        }

        // The editor has said why. Going on would send the reviewer a copy without the form's words.
        throw_unless($saved, Halt::class);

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

    /** Not yet stored: it is saved together with the page's copy. */
    private function newDraftWorkspace(EditPage $editPage, AuthenticatedUser $user): Workspace
    {
        $editPage->authorize('create', Workspace::class);

        return CreatePageDraftWorkspaceAction::make()->build($editPage->record, $user);
    }
}
