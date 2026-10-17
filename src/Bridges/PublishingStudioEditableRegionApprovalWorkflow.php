<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Bridges;

use Capell\Core\Facades\CapellCore;
use Capell\FrontendAuthoring\Contracts\EditableRegionApprovalWorkflow;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\GenerateWorkspacePreviewUrlAction;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Str;
use Override;
use RuntimeException;

final readonly class PublishingStudioEditableRegionApprovalWorkflow implements EditableRegionApprovalWorkflow
{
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

        $workspace = new Workspace([
            'name' => config('capell-frontend-authoring.workflow.workspace_name', 'Inline editor changes'),
            'slug' => 'inline-editor-' . now()->format('YmdHis') . '-' . Str::lower(Str::random(6)),
        ]);
        $workspace->created_by = $actorKey;
        $workspace->updated_by = $actorKey;
        $workspace->save();

        WorkspaceContext::runWith($workspace, function () use ($applyValue, $record, $workspace): void {
            $applyValue($record);

            if (in_array($record->getAttribute('workspace_id'), [null, 0, '0'], true)) {
                (new CopyOnWriteAction)->cloneForEdit($record, $workspace);

                return;
            }

            $record->save();
        });

        $workspace->submitForApproval($actor, 'Submitted from frontend inline editor.');

        $path = parse_url($currentUrl, PHP_URL_PATH);
        $freshWorkspace = $workspace->fresh();

        throw_unless($freshWorkspace instanceof Workspace, RuntimeException::class, 'Inline editing workspace must exist before generating a preview URL.');

        return GenerateWorkspacePreviewUrlAction::run(
            $freshWorkspace,
            is_string($path) ? $path : '/',
            actor: $actor,
        );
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
