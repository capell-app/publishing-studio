<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Review;

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\Gate;

/**
 * Keeps a page review and the workspace holding the page's staged changes in
 * step. Changes staged from the page editor are reviewed on the staged copy, so
 * approving the review signs off those changes for publishing, and sending the
 * review back reopens them for their author.
 */
final class StagedPageReview
{
    /**
     * The copy of this page whose staged changes are in review, if there is
     * one. Only a single-page review counts: a page that is part of a wider
     * workspace is reviewed with that workspace.
     */
    public static function copyInReview(Page $page): ?Page
    {
        if (blank($page->uuid)) {
            return null;
        }

        return Page::query()
            ->withoutGlobalScopes()
            ->where('uuid', $page->uuid)
            ->where('workspace_id', '>', 0)
            ->whereIn('workspace_id', Workspace::query()
                ->select('id')
                ->where('kind', WorkspaceKindEnum::SinglePageDraft->value)
                ->where('status', WorkspaceStatusEnum::InReview->value))
            ->first();
    }

    /** Whether this is the page itself while a staged copy of it is in review. */
    public static function isReviewedOnCopy(Page $page): bool
    {
        $workspaceId = $page->getAttributes()['workspace_id'] ?? 0;

        return (! is_numeric($workspaceId) || (int) $workspaceId === 0) && self::copyInReview($page) instanceof Page;
    }

    public static function approve(Page $page, AuthenticatedUser $actor): void
    {
        $workspace = self::workspaceInReview($page);

        if (! $workspace instanceof Workspace) {
            return;
        }

        Gate::forUser($actor)->authorize('approve', $workspace);

        $workspace->approve($actor);
    }

    public static function requestChanges(Page $page, AuthenticatedUser $actor, string $note): void
    {
        $workspace = self::workspaceInReview($page);

        if (! $workspace instanceof Workspace) {
            return;
        }

        Gate::forUser($actor)->authorize('reject', $workspace);

        $workspace->requestChanges($actor, $workspace->nextApprovalLevel(), $note);
    }

    private static function workspaceInReview(Page $page): ?Workspace
    {
        $copy = self::copyInReview($page);

        return $copy instanceof Page ? Workspace::query()->find($copy->workspace_id) : null;
    }
}
