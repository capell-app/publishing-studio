<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Frontend\Support\Cache\PageCacheInvalidator;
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
     * Owner morph columns, as [type column, id column], checked in order.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const array OWNER_COLUMNS = [
        ['translatable_type', 'translatable_id'],
        ['pageable_type', 'pageable_id'],
        ['related_type', 'related_id'],
        ['model_type', 'model_id'],
    ];

    /**
     * @param  array<class-string<Model>, array<int, int>>  $publishedModelIds
     */
    public function handle(array $publishedModelIds): void
    {
        if ($publishedModelIds === [] || ! app()->bound(PageCacheInvalidator::class)) {
            return;
        }

        $invalidator = resolve(PageCacheInvalidator::class);

        foreach ($this->owningPageables($publishedModelIds) as $pageable) {
            $invalidator->onSaved($pageable);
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

            foreach (self::OWNER_COLUMNS as [$typeColumn, $idColumn]) {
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
