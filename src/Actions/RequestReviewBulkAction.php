<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Submits each Open workspace the actor may submit for review, exactly as the
 * single Submit for approval action does, so every request starts a fresh review
 * round. Workspaces the actor cannot submit, or that are not Open, are skipped;
 * the returned counts reflect only workspaces actually submitted.
 */
class RequestReviewBulkAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  Collection<int, Workspace>  $publishingStudio
     * @return array{requested: int, skipped: int}
     */
    public function handle(Collection $publishingStudio, User $actor): array
    {
        $requested = 0;
        $skipped = 0;

        foreach ($publishingStudio as $workspace) {
            if (! Gate::forUser($actor)->inspect('submitForApproval', $workspace)->allowed()) {
                $skipped++;

                continue;
            }

            $workspace->submitForApproval($actor);

            $requested++;
        }

        return ['requested' => $requested, 'skipped' => $skipped];
    }
}
