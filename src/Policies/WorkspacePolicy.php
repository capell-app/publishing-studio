<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishAbility;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\Support\WorkspaceApprovers;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Workspace-scoped policy. Approval and publish decisions live here —
 * per-page approval has been folded into the workspace workflow.
 *
 * CRUD permission names are built via ResolvesShieldPermission to match the
 * host app's filament-shield.php configuration (case + separator). Workflow
 * permissions (approve, publish, submit) use the custom names defined in
 * PublishingStudioPermission.
 *
 * A workspace that holds one page's staged changes (a single-page draft with
 * nothing in it but the page, its translations, addresses and attachments) is
 * also open to the page's own permissions: anyone who can update the page may
 * view it and submit it for review, and anyone who may publish the page may
 * approve and publish it. They could change or publish the page directly, so
 * this grants nothing the page did not already allow.
 */
class WorkspacePolicy
{
    use ResolvesShieldPermission;

    private const string SUBJECT = 'Workspace';

    public function viewAny(Authenticatable $user): bool
    {
        if ($this->userHasPermission($user, self::permission('view_any', self::SUBJECT))) {
            return true;
        }

        return $this->userHasPermission($user, self::permission('view', self::SUBJECT));
    }

    public function view(Authenticatable $user, Workspace $workspace): bool
    {
        return ($this->userHasPermission($user, self::permission('view', self::SUBJECT)) || $this->pageAllows($user, $workspace, 'update'))
            && WorkspaceAccess::actorCanUseWorkspace($user, $workspace);
    }

    public function create(Authenticatable $user): bool
    {
        return $this->userHasPermission($user, self::permission('create', self::SUBJECT));
    }

    public function update(Authenticatable $user, Workspace $workspace): bool
    {
        return $this->userHasPermission($user, self::permission('update', self::SUBJECT))
            && WorkspaceAccess::actorCanUseWorkspace($user, $workspace)
            && $workspace->isEditable();
    }

    public function delete(Authenticatable $user, Workspace $workspace): bool
    {
        return $this->userHasPermission($user, self::permission('delete', self::SUBJECT))
            && WorkspaceAccess::actorCanUseWorkspace($user, $workspace);
    }

    public function deleteAny(Authenticatable $user): bool
    {
        // Deletion requires workspace access; an unscoped bulk grant cannot enforce it.
        return false;
    }

    /** Whoever may delete a workspace may bring it back, for as long as the delete window says. */
    public function restore(Authenticatable $user, Workspace $workspace): bool
    {
        return $workspace->canStillBeRestored() && $this->delete($user, $workspace);
    }

    public function restoreAny(Authenticatable $user): bool
    {
        return false;
    }

    public function forceDelete(Authenticatable $user, Workspace $workspace): bool
    {
        return false;
    }

    public function forceDeleteAny(Authenticatable $user): bool
    {
        return false;
    }

    public function replicate(Authenticatable $user, Workspace $workspace): bool
    {
        return false;
    }

    public function reorder(Authenticatable $user): bool
    {
        return false;
    }

    public function preview(Authenticatable $user, Workspace $workspace): bool
    {
        return $this->view($user, $workspace);
    }

    /** Submit a workspace for review (junior-level action). */
    public function submitForApproval(Authenticatable $user, Workspace $workspace): bool
    {
        if (! $this->userHasPermission($user, PublishingStudioPermission::SubmitWorkspaceForApproval->value) && ! $this->pageAllows($user, $workspace, 'update')) {
            return false;
        }

        return WorkspaceAccess::actorCanUseWorkspace($user, $workspace)
            && $workspace->status === WorkspaceStatusEnum::Open;
    }

    /**
     * Approve a workspace that is in review (senior-level action). Each
     * approval level in a review round needs a different person, and the author
     * may be one of them only when nobody else is left.
     */
    public function approve(Authenticatable $user, Workspace $workspace): bool
    {
        return $this->signOff($user, $workspace) && WorkspaceApprovers::roundAllows($user, $workspace);
    }

    /** Whether this person may sign off a workspace in review at all, whoever made it and whoever signed it before. */
    public function signOff(Authenticatable $user, Workspace $workspace): bool
    {
        if (! $this->userHasPermission($user, PublishingStudioPermission::ApproveWorkspace->value) && ! $this->publishesPageOf($user, $workspace)) {
            return false;
        }

        return WorkspaceAccess::actorCanUseWorkspace($user, $workspace)
            && $workspace->status === WorkspaceStatusEnum::InReview;
    }

    /** Whether the workspace holds one page's staged changes and this person may publish that page without any review. */
    public function publishesPageOf(Authenticatable $user, Workspace $workspace): bool
    {
        return $this->pageAllows($user, $workspace, PublishAbility::ABILITY);
    }

    /** Reject a workspace that is in review (senior-level action). */
    public function reject(Authenticatable $user, Workspace $workspace): bool
    {
        // Rejection requires the same approve permission — approvers can also reject.
        if (! $this->userHasPermission($user, PublishingStudioPermission::ApproveWorkspace->value) && ! $this->pageAllows($user, $workspace, PublishAbility::ABILITY)) {
            return false;
        }

        return WorkspaceAccess::actorCanUseWorkspace($user, $workspace)
            && $workspace->status === WorkspaceStatusEnum::InReview;
    }

    /** Publish an approved workspace onto live (release-level action). */
    public function publish(Authenticatable $user, Workspace $workspace): bool
    {
        if (! $this->userHasPermission($user, PublishingStudioPermission::PublishWorkspace->value) && ! $this->pageAllows($user, $workspace, PublishAbility::ABILITY)) {
            return false;
        }

        return WorkspaceAccess::actorCanUseWorkspace($user, $workspace) && in_array($workspace->status, [
            WorkspaceStatusEnum::Approved,
            WorkspaceStatusEnum::Scheduled,
        ], true);
    }

    /**
     * Whether this workspace holds only one page's staged changes and the page
     * itself allows the ability: `update` for viewing and submitting, the
     * page's publish ability for approving and publishing.
     */
    private function pageAllows(Authenticatable $user, Workspace $workspace, string $ability): bool
    {
        if ($workspace->kind !== WorkspaceKindEnum::SinglePageDraft) {
            return false;
        }

        $allowedTables = array_map(
            static fn (string $modelClass): string => (new $modelClass)->getTable(),
            [Page::class, Translation::class, PageUrl::class, AssetAttachment::class],
        );

        foreach (WorkspaceRegistry::modelClasses() as $modelClass) {
            if (in_array((new $modelClass)->getTable(), $allowedTables, true)) {
                continue;
            }

            if ($modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspace->getKey())->exists()) {
                return false;
            }
        }

        $pages = Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->getKey())->get();

        if ($pages->count() !== 1) {
            return false;
        }

        $page = $pages->sole();

        if (! $this->holdsOnlyRowsOf($workspace, $page)) {
            return false;
        }

        return $ability === PublishAbility::ABILITY
            ? PublishAbility::allows($user, $page)
            : Gate::forUser($user)->allows($ability, $page);
    }

    /**
     * Whether every translation, address and attachment in the workspace
     * belongs to its one page: the staged copy, or the live page it copies.
     * A row of any other page or site would ride along on a review the page's
     * own permissions approve.
     */
    private function holdsOnlyRowsOf(Workspace $workspace, Page $copy): bool
    {
        $pageIds = Page::query()
            ->withoutGlobalScopes()
            ->where('uuid', $copy->uuid)
            ->pluck('id')
            ->push($copy->getKey())
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->unique()
            ->values()
            ->all();
        $morphClass = $copy->getMorphClass();

        $owners = [
            [Translation::class, 'translatable_type', 'translatable_id'],
            [PageUrl::class, 'pageable_type', 'pageable_id'],
            [AssetAttachment::class, 'related_type', 'related_id'],
        ];

        foreach ($owners as [$modelClass, $typeColumn, $idColumn]) {
            $foreign = $modelClass::query()
                ->withoutGlobalScopes()
                ->where('workspace_id', $workspace->getKey())
                ->where(static function (Builder $query) use ($typeColumn, $idColumn, $morphClass, $pageIds): void {
                    $query->whereNull($typeColumn)
                        ->orWhereNull($idColumn)
                        ->orWhere($typeColumn, '!=', $morphClass)
                        ->orWhereNotIn($idColumn, $pageIds);
                })
                ->exists();

            if ($foreign) {
                return false;
            }
        }

        return true;
    }

    /**
     * Safe permission check that tolerates environments where Shield has not
     * yet generated the workspace CRUD permissions (tests, fresh installs).
     */
    private function userHasPermission(Authenticatable $user, string $permission): bool
    {
        try {
            return resolve(UserAccess::class)->hasPermission($user, $permission);
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }
}
