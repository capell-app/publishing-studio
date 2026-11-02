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

        $direct = static fn (Builder $assignments): Builder => $assignments
            ->whereNull('decision')->where('reviewer_type', $actor->getMorphClass())
            ->where('reviewer_id', $actor->getAuthIdentifier());

        $query->where('status', WorkspaceStatusEnum::InReview);

        return $scope === 'assigned'
            ? $query->whereHas('reviewAssignments', $direct)
            : $query->whereDoesntHave('reviewAssignments', $direct)
                ->whereHas('reviewAssignments', static fn (Builder $assignments): Builder => $assignments
                    ->whereNull('decision')->whereNull('reviewer_type')->whereNull('reviewer_id'));
    }
}
