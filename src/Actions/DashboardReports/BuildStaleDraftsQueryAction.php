<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\DashboardReports;

use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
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
    public function handle(int $thresholdDays = 14): Builder
    {
        $cutoff = now()->subDays($thresholdDays);

        return Workspace::query()
            ->with('editor')
            ->whereIn('status', [
                WorkspaceStatusEnum::Open->value,
                WorkspaceStatusEnum::InReview->value,
            ])
            ->where('updated_at', '<', $cutoff);
    }
}
