<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\DashboardReports;

use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildScheduledPublishingQueryAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Builder<Page>
     */
    public function handle(): Builder
    {
        return Page::query()
            ->where(function (Builder $inner): void {
                $inner->where('visible_from', '>', now())
                    ->orWhere('visible_until', '>', now());
            });
    }
}
