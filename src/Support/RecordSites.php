<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Models\Site;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Collects the sites that records are on. A part of another record, such as its words or a picture, is on the site of that
 * record, and on none when that record is gone. What names no site, such as a theme or a shared layout, is on every site.
 */
final class RecordSites
{
    /** Columns that name the record a row is part of, as [type column, id column], in the order to look. */
    public const array OWNER_COLUMNS = [
        ['translatable_type', 'translatable_id'],
        ['pageable_type', 'pageable_id'],
        ['related_type', 'related_id'],
        ['model_type', 'model_id'],
    ];

    /** @var array<int, true> */
    private array $siteIds = [];

    private bool $everySite = false;

    /** @var array<class-string<Model>, array<int, true>> */
    private array $seen = [];

    public function __construct(private readonly TableColumnCache $schema = new TableColumnCache) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<array-key, int>  $ids
     */
    public function add(string $modelClass, array $ids): void
    {
        $seen = $this->seen[$modelClass] ?? [];
        $new = array_diff_key(array_fill_keys($ids, true), $seen);
        $this->seen[$modelClass] = $seen + $new;
        $model = new $modelClass;

        foreach (array_chunk(array_keys($new), 1000) as $chunk) {
            $this->look($model, static fn (array $columns): Collection => DB::table($model->getTable())->whereIn($model->getKeyName(), $chunk)->distinct()->get($columns));
        }
    }

    /**
     * Rows of one type that are not stored like this: words that a roll back writes again, or what a row said until now.
     *
     * @param  array<array-key, Model>  $rows
     */
    public function addRows(array $rows): void
    {
        if ($rows !== []) {
            $this->look($rows[array_key_first($rows)], static fn (): Collection => new Collection($rows));
        }
    }

    public function areEverySite(): bool
    {
        return $this->everySite;
    }

    /** @return list<int> the sites that the records name, without those that only follow from being on every site */
    public function named(): array
    {
        return array_keys($this->siteIds);
    }

    /** @return EloquentCollection<int, Site> */
    public function sites(): EloquentCollection
    {
        return Site::query()->withoutGlobalScopes()
            ->whereKey(array_keys($this->siteIds))
            ->when($this->everySite, static fn (Builder $sites): Builder => $sites
                ->orWhere(static fn (Builder $live): Builder => $live->where('workspace_id', 0)->whereNull('deleted_at')))
            ->orderBy('name')
            ->get();
    }

    /** @param  Closure(list<string>): Collection<int, covariant object>  $rows  Gives these columns of the rows to look at. */
    private function look(Model $model, Closure $rows): void
    {
        $table = $model->getTable();
        $siteColumn = $model instanceof Site ? $model->getKeyName() : 'site_id';

        if ($this->schema->hasColumn($table, $siteColumn)) {
            foreach ($rows([$siteColumn])->pluck($siteColumn) as $siteId) {
                if ($siteId === null) {
                    $this->everySite = true;
                } else {
                    $this->siteIds[RecordKeys::int($siteId)] = true;
                }
            }

            return;
        }

        foreach (self::OWNER_COLUMNS as [$type, $id]) {
            if (! $this->schema->hasColumn($table, $type) || ! $this->schema->hasColumn($table, $id)) {
                continue;
            }

            foreach ($rows([$type, $id])->groupBy($type) as $morph => $ofType) {
                $ownerClass = Relation::getMorphedModel((string) $morph) ?? (string) $morph;

                if (is_a($ownerClass, Model::class, true)) {
                    $this->add($ownerClass, RecordKeys::all($ofType->pluck($id)));
                } else {
                    // No owner, or one whose type no installed package knows, does not say where this is.
                    $this->everySite = true;
                }
            }

            return;
        }

        $this->everySite = $this->everySite || $rows([$model->getKeyName()])->isNotEmpty();
    }
}
