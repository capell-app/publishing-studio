<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Releases every live row a workspace was shadowing, across all registered
 * models, once the workspace is gone. A mark left behind would keep claiming
 * the row for a workspace nobody can open, so no later draft or review of that
 * row could start.
 */
final class ReleaseWorkspaceShadowsAction
{
    use AsFake;
    use AsObject;

    public function handle(Workspace $workspace): void
    {
        foreach (array_keys(WorkspaceRegistry::all()) as $modelClass) {
            /** @var Model $prototype */
            $prototype = new $modelClass;
            $table = $prototype->getTable();

            if (! Schema::hasColumn($table, 'shadowed_by_workspace_id')) {
                continue;
            }

            DB::table($table)
                ->where('workspace_id', 0)
                ->where('shadowed_by_workspace_id', $workspace->id)
                ->update(['shadowed_by_workspace_id' => 0]);
        }
    }
}
