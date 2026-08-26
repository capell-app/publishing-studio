<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\DashboardReports;

use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildStaleDraftsQueryAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Builder<Workspace>
     */
    public function handle(int $thresholdDays = 14, ?Authenticatable $actor = null): Builder
    {
        $cutoff = now()->subDays($thresholdDays);

        return WorkspaceAccess::scopeVisibleTo(Workspace::query()->with('editor'), $actor)
            ->whereIn('status', [
                WorkspaceStatusEnum::Open->value,
                WorkspaceStatusEnum::InReview->value,
            ])
            ->where('updated_at', '<', $cutoff);
    }
}
