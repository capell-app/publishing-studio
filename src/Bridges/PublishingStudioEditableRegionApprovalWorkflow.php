<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Bridges;

use Capell\Core\Facades\CapellCore;
use Capell\FrontendAuthoring\Contracts\EditableRegionApprovalWorkflow;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\GenerateWorkspacePreviewUrlAction;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;
use Override;
use RuntimeException;

final readonly class PublishingStudioEditableRegionApprovalWorkflow implements EditableRegionApprovalWorkflow
{
    private const string SLUG_PREFIX = 'inline-editor-';

    #[Override]
    public function supports(Model $record): bool
    {
        return CapellCore::isPackageInstalled(PublishingStudioServiceProvider::$packageName)
            && WorkspaceRegistry::isRegistered($record::class);
    }

    /**
     * @param  Closure(Model): void  $applyValue
     */
    #[Override]
    public function saveForApproval(
        Model $record,
        Authenticatable $actor,
        string $currentUrl,
        Closure $applyValue,
    ): string {
        abort_unless($actor instanceof User, 409);
        $actorKey = $this->actorKey($actor);
        $pageKey = $this->pageKey($currentUrl);

        $workspace = DB::transaction(function () use ($record, $actor, $actorKey, $pageKey, $applyValue): Workspace {
            $workspace = $this->isLive($record)
                ? $this->editLiveRecord($record, $actorKey, $pageKey, $applyValue)
                : $this->editWorkspaceRecord($record, $actor, $actorKey, $applyValue);

            // One approval request per workspace: a workspace already waiting for its first
            // decision keeps the request it has, and the approver sees the latest edits.
            if ($workspace->status === WorkspaceStatusEnum::Open) {
                $workspace->submitForApproval($actor, 'Submitted from frontend inline editor.');
            }

            return $workspace;
        });

        $path = parse_url($currentUrl, PHP_URL_PATH);
        $freshWorkspace = $workspace->fresh();

        throw_unless($freshWorkspace instanceof Workspace, RuntimeException::class, 'Inline editing workspace must exist before generating a preview URL.');

        return GenerateWorkspacePreviewUrlAction::run(
            $freshWorkspace,
            is_string($path) ? $path : '/',
            actor: $actor,
        );
    }

    /**
     * A live record is edited in the editor's own inline workspace for this page, reusing it
     * while it is still accepting edits so every save lands in one draft instead of forking a
     * workspace per field.
     *
     * @param  Closure(Model): void  $applyValue
     */
    private function editLiveRecord(Model $record, int $actorKey, string $pageKey, Closure $applyValue): Workspace
    {
        $workspace = $this->reusableWorkspace($actorKey, $pageKey) ?? $this->createWorkspace($actorKey, $pageKey);

        WorkspaceContext::runWith($workspace, function () use ($applyValue, $record, $workspace): void {
            $draft = $this->draftOf($record, $workspace);

            if ($draft instanceof Model) {
                $applyValue($draft);
                $draft->save();

                return;
            }

            $applyValue($record);

            try {
                (new CopyOnWriteAction)->cloneForEdit($record, $workspace);
            } catch (LogicException $logicException) {
                // Another workspace (another editor's, or one already approved) holds this row.
                abort(409, $logicException->getMessage());
            }
        });

        return $workspace;
    }

    /**
     * A record that already lives in a workspace (an inline edit made while previewing it) is
     * saved into that workspace, and that workspace is the one submitted for approval. Only the
     * workspace's own editor, or someone the policy lets update it, may write into it.
     *
     * @param  Closure(Model): void  $applyValue
     */
    private function editWorkspaceRecord(Model $record, User $actor, int $actorKey, Closure $applyValue): Workspace
    {
        $workspaceId = $record->getAttribute('workspace_id');
        $workspace = is_int($workspaceId) || (is_string($workspaceId) && ctype_digit($workspaceId))
            ? Workspace::query()->whereKey((int) $workspaceId)->lockForUpdate()->first()
            : null;

        abort_unless($workspace instanceof Workspace && $this->acceptsEdits($workspace), 409);
        abort_unless(
            (int) $workspace->created_by === $actorKey || Gate::forUser($actor)->allows('update', $workspace),
            403,
        );

        WorkspaceContext::runWith($workspace, function () use ($applyValue, $record): void {
            $applyValue($record);
            $record->save();
        });

        return $workspace;
    }

    private function isLive(Model $record): bool
    {
        return in_array($record->getAttribute('workspace_id'), [null, 0, '0'], true);
    }

    /** One short key per host and path, so an editor's workspace never spans pages (or sites). */
    private function pageKey(string $currentUrl): string
    {
        $host = parse_url($currentUrl, PHP_URL_HOST);
        $path = parse_url($currentUrl, PHP_URL_PATH);

        return substr(hash('sha256', (is_string($host) ? $host : '') . '|' . (is_string($path) ? $path : '/')), 0, 10);
    }

    private function createWorkspace(int $actorKey, string $pageKey): Workspace
    {
        $workspace = new Workspace([
            'name' => config('capell-frontend-authoring.workflow.workspace_name', 'Inline editor changes'),
            'slug' => self::SLUG_PREFIX . $pageKey . '-' . now()->format('YmdHis') . '-' . Str::lower(Str::random(6)),
        ]);
        $workspace->created_by = $actorKey;
        $workspace->updated_by = $actorKey;
        $workspace->save();

        return $workspace;
    }

    /** The editor's own inline workspace for this page, locked, if it still accepts edits. */
    private function reusableWorkspace(int $actorKey, string $pageKey): ?Workspace
    {
        $ids = Workspace::query()
            ->where('created_by', $actorKey)
            ->where('slug', 'like', self::SLUG_PREFIX . $pageKey . '-%')
            ->whereIn('status', [WorkspaceStatusEnum::Open->value, WorkspaceStatusEnum::InReview->value])
            ->latest('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $workspace = Workspace::query()->whereKey($id)->lockForUpdate()->first();

            if ($workspace instanceof Workspace && $this->acceptsEdits($workspace)) {
                return $workspace;
            }
        }

        return null;
    }

    /**
     * Open, or in review with no reviewer decision since the latest submission, so edits cannot
     * slip past a decision already made while an earlier round's decisions do not lock it forever.
     */
    private function acceptsEdits(Workspace $workspace): bool
    {
        return match ($workspace->status) {
            WorkspaceStatusEnum::Open => true,
            WorkspaceStatusEnum::InReview => ! $workspace->approvals()
                ->where('action', '!=', WorkspaceApprovalActionEnum::Submitted->value)
                ->where('id', '>', $this->latestSubmissionId($workspace))
                ->exists(),
            default => false,
        };
    }

    private function latestSubmissionId(Workspace $workspace): int
    {
        $id = $workspace->approvals()
            ->where('action', WorkspaceApprovalActionEnum::Submitted->value)
            ->max('id');

        return is_numeric($id) ? (int) $id : 0;
    }

    /** The workspace's own copy of a live record the workspace has already forked. */
    private function draftOf(Model $record, Workspace $workspace): ?Model
    {
        $shadowedBy = $record->getAttribute('shadowed_by_workspace_id');

        if (! is_numeric($shadowedBy) || (int) $shadowedBy !== $workspace->id) {
            return null;
        }

        $query = $record::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id);
        $uuid = $record->getAttribute('uuid');

        if (is_string($uuid) && $uuid !== '') {
            return $query->where('uuid', $uuid)->first();
        }

        // Models without a uuid are matched by the unique key they are registered under.
        $naturalKey = WorkspaceRegistry::get($record::class)->naturalKey;

        if ($naturalKey === []) {
            return null;
        }

        foreach ($naturalKey as $column) {
            $query->where($column, $record->getAttribute($column));
        }

        return $query->first();
    }

    private function actorKey(User $actor): int
    {
        $actorKey = $actor->getKey();

        if (is_int($actorKey)) {
            return $actorKey;
        }

        throw_unless(is_string($actorKey) && ctype_digit($actorKey), RuntimeException::class, 'Frontend authoring approval actors must have an integer model key.');

        return (int) $actorKey;
    }
}
