<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\References\SwitchLiveCopy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/**
 * Publishing words on their own, as an inline edit does, removes the row they
 * replace, because both cannot hold its unique key. The release history keeps
 * what that row said, so a rollback can write it again.
 */
final readonly class OverwrittenRows
{
    public function __construct(private TableColumnCache $schema = new TableColumnCache) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<string>  $naturalKey
     * @param  array<int, int>  $targetIds
     * @return array<int, array<string, mixed>|null> what was live in place of each row brought back, by the row's id
     */
    public function bringBack(Version $target, string $modelClass, array $naturalKey, array $targetIds, SwitchLiveCopy $switch): array
    {
        $table = (new $modelClass)->getTable();
        $replaced = [];

        foreach ($this->missing($target, $modelClass, $targetIds) as $id => $row) {
            $holders = $modelClass::query()->withoutGlobalScopes()->where('workspace_id', 0)
                ->where(static function (Builder $query) use ($naturalKey, $row): void {
                    foreach ($naturalKey as $column) {
                        $query->where($column, $row->getAttribute($column));
                    }
                })->get();

            // The target release has its own row there already.
            if ($holders->contains(static fn (Model $holder): bool => in_array($holder->getKey(), $targetIds, true))) {
                continue;
            }

            $holder = $holders->first();
            $replaced[$id] = $holder instanceof Model ? RecordPublishingRevisionAction::payloadFor($holder) : null;

            // The two cannot be stored at once, so what refers to the holder moves while the key is free.
            DB::table($table)->whereIn('id', $holders->modelKeys())->update(['workspace_id' => PHP_INT_MAX]);
            $row->saveQuietly();

            if ($holder instanceof Model) {
                $switch->restore($row, [$holder], $target);
            }

            DB::table($table)->whereIn('id', $holders->modelKeys())->delete();
        }

        return $replaced;
    }

    /**
     * The rows that a release lists and that are gone, as {@see self::bringBack()} writes them again.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<int, int>  $targetIds
     * @return array<int, Model> by id
     */
    public function missing(Version $target, string $modelClass, array $targetIds): array
    {
        $table = (new $modelClass)->getTable();
        $rows = [];

        foreach (array_chunk($targetIds, 1000) as $ids) {
            $missingIds = array_values(array_diff($ids, RecordKeys::all(DB::table($table)->whereIn('id', $ids)->pluck('id'))));

            foreach ($this->lastKnownStates($modelClass, $missingIds) as $id => $payload) {
                $row = new $modelClass;

                foreach ($payload as $column => $value) {
                    if ($this->schema->hasColumn($table, (string) $column)) {
                        $row->setAttribute((string) $column, $value);
                    }
                }

                $row->forceFill(['workspace_id' => 0, 'shadowed_by_workspace_id' => 0, 'deleted_at' => null]);
                $this->attachToRestoredOwner($row, $target);
                $row->timestamps = false;
                $rows[$id] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<int>  $ids
     * @return array<int, array<array-key, mixed>> by id
     */
    private function lastKnownStates(string $modelClass, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $revisions = PublishingRevision::query()
            ->where('revisionable_type', $modelClass)
            ->where(static fn (Builder $query): Builder => $query->whereIn('before_payload->id', $ids)->orWhereIn('after_payload->id', $ids))
            ->orderBy('id')
            ->get();
        $states = [];

        foreach ($revisions as $revision) {
            // A later revision that names the row as replaced holds its last state; its own publish holds its first.
            foreach ([$revision->after_payload, $revision->before_payload] as $payload) {
                $id = $payload['id'] ?? null;

                if ($payload !== null && is_int($id) && in_array($id, $ids, true)) {
                    $states[$id] = $payload;
                }
            }
        }

        return $states;
    }

    /** The words belong to whichever copy of their record the target release had live. */
    private function attachToRestoredOwner(Model $row, Version $target): void
    {
        $morph = $row->getAttribute('translatable_type');
        $ownerClass = is_string($morph) ? (Relation::getMorphedModel($morph) ?? $morph) : null;

        if ($ownerClass === null || ! is_a($ownerClass, Model::class, true)) {
            return;
        }

        $owner = $ownerClass::query()->withoutGlobalScopes()->whereKey($row->getAttribute('translatable_id'))->first();
        $uuid = $owner instanceof Model ? RecordUuidResolver::resolve($owner) : null;
        $ownerId = $uuid === null ? null : $ownerClass::query()->withoutGlobalScopes()
            ->where('uuid', $uuid)->whereKey($target->manifestIdsFor($ownerClass))->value((new $ownerClass)->getKeyName());

        if ($ownerId !== null) {
            $row->setAttribute('translatable_id', $ownerId);
        }
    }
}
