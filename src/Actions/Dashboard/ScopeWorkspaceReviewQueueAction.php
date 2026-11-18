<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Dashboard;

use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ScopeWorkspaceReviewQueueAction
{
    use AsFake;
    use AsObject;

    /** @param Builder<Workspace> $query
     * @return Builder<Workspace>
     */
    public function handle(Builder $query, ?Authenticatable $actor, string $scope): Builder
    {
        if (! in_array($scope, ['assigned', 'shared'], true)) {
            return $query;
        }
        if (! $actor instanceof Model) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('status', WorkspaceStatusEnum::InReview);

        // A reviewer's queue is the workspaces in review they have not yet signed off in the
        // current round; the shared queue is the ones they have, now waiting on other approvers.
        return $scope === 'assigned'
            ? $query->whereNotIn('id', Workspace::query()->select('id')->approvedInCurrentRoundBy($actor))
            : $query->whereIn('id', Workspace::query()->select('id')->approvedInCurrentRoundBy($actor));
    }
}
