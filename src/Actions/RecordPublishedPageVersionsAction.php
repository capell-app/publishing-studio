<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Models\Page;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Records each page a workspace publish made live as a version in Core's
 * single page versions store, labelled with the release name. Publishing
 * moves rows with query updates, so no ordinary save records them; without
 * this, published changes would be missing from the page's Versions tab and
 * could not be compared or restored there.
 *
 * Older Core releases have no versions store API; the publish then carries on
 * and keeps its own publishing revisions only.
 */
final class RecordPublishedPageVersionsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<string>  $pageUuids
     */
    public function handle(array $pageUuids, string $label): void
    {
        if ($pageUuids === [] || ! class_exists(RecordPageVersionAction::class) || ! enum_exists(PageVersionSource::class)) {
            return;
        }

        Page::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', 0)
            ->whereIn('uuid', array_values(array_unique($pageUuids)))
            ->whereNull('deleted_at')
            ->with(['translations', 'pageUrls'])
            ->each(static function (Page $page) use ($label): void {
                RecordPageVersionAction::run($page, PageVersionSource::Publish, $label);
            });
    }
}
