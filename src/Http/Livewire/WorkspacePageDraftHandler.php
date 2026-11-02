<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Http\Livewire;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\CreatePageDraftWorkspaceAction;
use Capell\PublishingStudio\Actions\DeletePageDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use InvalidArgumentException;

class WorkspacePageDraftHandler
{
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

        $editPage->stripCountAttributes($editPage->record);

        // The save below runs its after-save hooks against the page held by
        // the editor. Copy-on-write would shadow the live row mid-save and
        // leave the editor holding a row the workspace can no longer see, so
        // the editor holds the workspace's own copy while it saves. It is
        // handed back afterwards because the caller finishes its own work in
        // the live context, where the editor's page is the live row.
        $liveRecord = $editPage->record;
        $editPage->record = $this->draftFor($liveRecord, $target);

        try {
            WorkspaceContext::runWith($target, function () use ($editPage): void {
                $editPage->save(shouldRedirect: false);
            });
        } finally {
            $editPage->record = $liveRecord;
        }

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
