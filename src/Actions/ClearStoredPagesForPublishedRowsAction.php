<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Facades\CapellCore;
use Capell\HtmlCache\Actions\ClearCachedUrlsForModelAction;
use Capell\HtmlCache\Actions\MarkCachedUrlsForModelStaleAction;
use Capell\HtmlCache\Support\Cache\OutdatedStoredPages;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Clears the stored HTML of every page that shows a row a publish or rollback
 * replaced, wherever that page lives.
 *
 * HTML Cache records which rows each stored page showed and clears a page when
 * one of them is saved. The publisher replaces live rows without model events,
 * so nothing clears those pages unless it is asked to here. The work is done
 * after commit, so a rehearsed publish that is rolled back clears nothing.
 *
 * @method static void run(array<class-string<Model>, array<int, int>> $replacedModelIds, array<class-string<Model>, array<int, int>> $publishedModelIds)
 */
final class ClearStoredPagesForPublishedRowsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<class-string<Model>, array<int, int>>  $replacedModelIds  Rows that left live, which stored pages were recorded against.
     * @param  array<class-string<Model>, array<int, int>>  $publishedModelIds  Rows that became live, whose owning page is cleared at its own address.
     */
    public function handle(array $replacedModelIds, array $publishedModelIds): void
    {
        // Composer always brings HTML Cache along, so its code can be present while it is not installed here.
        $storesPages = CapellCore::isPackageAvailable('capell-app/html-cache') && CapellCore::isPackageInstalled('capell-app/html-cache');

        if (! $storesPages) {
            return;
        }

        $targets = [];

        foreach ($replacedModelIds as $modelClass => $modelIds) {
            try {
                $morphClass = (new $modelClass)->getMorphClass();
            } catch (ClassMorphViolationException) {
                // HTML Cache records rows by morph alias, so it never recorded one of these.
                continue;
            }

            foreach ($modelIds as $modelId) {
                $targets[$morphClass][$modelId] = true;
            }
        }

        foreach (resolve(InvalidatePublishedWorkspaceFrontendCacheAction::class)->owningPageables($publishedModelIds) as $pageable) {
            $pageableId = $pageable->getKey();

            if (is_numeric($pageableId)) {
                $targets[$pageable->getMorphClass()][(int) $pageableId] = true;
            }
        }

        // Part of publishing itself, so that visitors do not wait for a queue worker. An older HTML Cache lacks it.
        $withoutAWorker = class_exists(OutdatedStoredPages::class);
        $refreshesOnSchedule = config('capell-html-cache.invalidation.mode', 'instant') === 'scheduled';

        foreach ($targets as $morphClass => $modelIds) {
            foreach (array_keys($modelIds) as $modelId) {
                match (true) {
                    $withoutAWorker => resolve(OutdatedStoredPages::class)->modelChanged($morphClass, $modelId),
                    $refreshesOnSchedule => MarkCachedUrlsForModelStaleAction::dispatch($morphClass, $modelId)->afterCommit(),
                    default => ClearCachedUrlsForModelAction::dispatch($morphClass, $modelId)->afterCommit(),
                };
            }
        }
    }
}
