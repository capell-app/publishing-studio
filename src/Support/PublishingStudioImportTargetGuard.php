<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\MigrationAssistant\Contracts\ImportTargetGuard;
use Capell\MigrationAssistant\Exceptions\ImportExecutionAuthorizationException;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Override;

/** Lets an import write only into a workspace that is still open, so nothing goes live under an approval given before it. */
final class PublishingStudioImportTargetGuard implements ImportTargetGuard
{
    #[Override]
    public function holdOpen(int $targetContextId): void
    {
        // Locked, so nobody can send it for approval between this question and the write that follows it.
        $workspace = Workspace::query()->withTrashed()->whereKey($targetContextId)->lockForUpdate()->first();

        if (! $workspace instanceof Workspace || $workspace->trashed() || $workspace->status === WorkspaceStatusEnum::Abandoned) {
            throw $this->refusal('retry_discarded', $workspace);
        }

        if ($workspace->status === WorkspaceStatusEnum::InReview) {
            throw $this->refusal('retry_in_review', $workspace);
        }

        if (! $workspace->isEditable()) {
            throw $this->refusal('retry_closed', $workspace);
        }

        $person = Auth::user();

        // The right that the import started with. Somebody who lost it since may not go on.
        if ($person instanceof Authenticatable && Gate::denies('update', $workspace) && Gate::denies('create', Workspace::class)) {
            throw new ImportExecutionAuthorizationException((string) __('capell-publishing-studio::import.person_refused', ['person' => PersonName::of($person)]));
        }
    }

    #[Override]
    public function withoutDiscarded(Builder $pages): Builder
    {
        return $pages->whereNotIn(
            $pages->qualifyColumn('workspace_id'),
            Workspace::query()
                ->withTrashed()
                ->where(static fn (Builder $discarded): Builder => $discarded
                    ->whereNotNull('deleted_at')
                    ->orWhere('status', WorkspaceStatusEnum::Abandoned->value))
                ->select('id'),
        );
    }

    private function refusal(string $reason, ?Workspace $workspace): ImportExecutionAuthorizationException
    {
        // Literal keys keep every sentence visible to the translation drift check.
        $replace = [
            'workspace' => $workspace->name ?? '',
            'status' => (string) $workspace?->status->getLabel(),
            'request' => (string) __('capell-admin::workspace.actions.request_changes'),
        ];

        return new ImportExecutionAuthorizationException((string) match ($reason) {
            'retry_in_review' => __('capell-publishing-studio::import.retry_in_review', $replace),
            'retry_closed' => __('capell-publishing-studio::import.retry_closed', $replace),
            default => __('capell-publishing-studio::import.retry_discarded', $replace),
        });
    }
}
