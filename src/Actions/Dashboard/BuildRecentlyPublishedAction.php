<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Dashboard;

use Capell\Admin\Data\Dashboard\RecentlyPublishedData;
use Capell\Admin\Data\Dashboard\RecentlyPublishedItemData;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Support\Dashboard\LivePages;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelData\DataCollection;

/** The pages that were published last, by a workspace or in the editor, on the sites the signed-in person works on. */
final class BuildRecentlyPublishedAction
{
    use AsFake;
    use AsObject;

    public function handle(int $limit = 10, ?Site $site = null): RecentlyPublishedData
    {
        $items = LivePages::lastPublished($limit, $site)
            ->map(static fn (array $entry): RecentlyPublishedItemData => new RecentlyPublishedItemData(
                pageId: $entry['page']->id,
                title: $entry['page']->name,
                siteName: $entry['page']->site instanceof Site ? $entry['page']->site->name : '',
                publishedAt: $entry['publishedAt']?->toIso8601String(),
                editUrl: PageResource::getUrl('edit', ['record' => $entry['page']]),
            ));

        return new RecentlyPublishedData(
            items: RecentlyPublishedItemData::collect($items->all(), DataCollection::class),
        );
    }
}
