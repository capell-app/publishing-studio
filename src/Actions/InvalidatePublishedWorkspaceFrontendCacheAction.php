<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Concerns\HasTranslations;
use Capell\Core\Models\Translation;
use Capell\Frontend\Support\Cache\FrontendCacheInvalidationObserver;
use Capell\Frontend\Support\Cache\PageCacheInvalidator;
use Capell\PublishingStudio\Support\RecordSites;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Clears the public page cache for every page a publish or rollback changed.
 *
 * Changed rows are often not pages themselves: an inline-editor approval
 * publishes only translations, URLs, media or asset attachments. Each row is
 * traced to the page that owns it through its owner morph columns.
 */
class InvalidatePublishedWorkspaceFrontendCacheAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<class-string<Model>, array<int, int>>  $publishedModelIds  Rows whose pages are cleared.
     * @param  array<class-string<Model>, array<int, int>>  $switchedModelIds  Rows that became live or left live. Pages that show one that is not a page are cleared too.
     */
    public function handle(array $publishedModelIds, array $switchedModelIds = []): void
    {
        if (! app()->bound(PageCacheInvalidator::class)) {
            return;
        }

        $invalidator = resolve(PageCacheInvalidator::class);

        foreach ($this->owningPageables($publishedModelIds) as $pageable) {
            $invalidator->onSaved($pageable);
        }

        // Not the registry itself: a record handed to it with nothing changed on it reads as one that reached its publish date.
        $observer = resolve(FrontendCacheInvalidationObserver::class);

        foreach ($switchedModelIds as $modelClass => $modelIds) {
            if (is_a($modelClass, Pageable::class, true)) {
                continue;
            }

            // Core knows which pages show a section by the copy they were built from, which may be the one that left live.
            foreach (array_unique($modelIds) as $modelId) {
                // Words published on their own delete the row they replace; Core only needs to know which one it was.
                $model = $modelClass::query()->withoutGlobalScopes()->find($modelId)
                    ?? (new $modelClass)->forceFill([(new $modelClass)->getKeyName() => $modelId]);
                $observer->saved($model);

                // A section's words go live and leave with it, so no release lists them.
                if (in_array(HasTranslations::class, class_uses_recursive($modelClass), true)) {
                    Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $model)->get()
                        ->each($observer->saved(...));
                }
            }
        }
    }

    /**
     * @param  array<class-string<Model>, array<int, int>>  $changedModelIds
     * @return list<Model&Pageable>
     */
    public function owningPageables(array $changedModelIds): array
    {
        /** @var array<class-string<Model>, array<int, int>> $pageableIds */
        $pageableIds = [];

        foreach ($changedModelIds as $modelClass => $modelIds) {
            $uniqueModelIds = array_values(array_unique(array_map(intval(...), $modelIds)));

            if ($uniqueModelIds === [] || ! is_a($modelClass, Model::class, true)) {
                continue;
            }

            if (is_a($modelClass, Pageable::class, true)) {
                $pageableIds[$modelClass] = [...$pageableIds[$modelClass] ?? [], ...$uniqueModelIds];

                continue;
            }

            $model = new $modelClass;
            $attributes = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());

            foreach (RecordSites::OWNER_COLUMNS as [$typeColumn, $idColumn]) {
                if (! in_array($typeColumn, $attributes, true) || ! in_array($idColumn, $attributes, true)) {
                    continue;
                }

                $owners = $model->newQueryWithoutScopes()
                    ->whereIn($model->getKeyName(), $uniqueModelIds)
                    ->whereNotNull($idColumn)
                    ->get([$typeColumn, $idColumn]);

                foreach ($owners as $owner) {
                    $ownerType = $owner->getAttribute($typeColumn);
                    $ownerClass = is_string($ownerType) ? (Relation::getMorphedModel($ownerType) ?? $ownerType) : null;
                    $ownerId = $owner->getAttribute($idColumn);

                    if ($ownerClass === null || ! is_numeric($ownerId) || ! is_a($ownerClass, Pageable::class, true) || ! is_a($ownerClass, Model::class, true)) {
                        continue;
                    }

                    $pageableIds[$ownerClass][] = (int) $ownerId;
                }

                break;
            }
        }

        $pageables = [];

        foreach ($pageableIds as $pageableClass => $ids) {
            $pageableClass::query()
                ->withoutGlobalScopes()
                ->whereIn(new $pageableClass()->getKeyName(), array_values(array_unique($ids)))
                ->with('translations')
                ->each(function (Model $pageable) use (&$pageables): void {
                    if ($pageable instanceof Pageable) {
                        $pageables[] = $pageable;
                    }
                });
        }

        return $pageables;
    }
}
