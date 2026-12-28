<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\PublishingStudio\Actions\RecordPublishingRevisionAction;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Publishes and rolls back the types whose live row keeps its id, see {@see RecordRule::updatesLive()}. The live row is
 * saved as an editor would save it, so whatever follows such a save follows this one too.
 */
final readonly class UpdateLiveRow
{
    /** Which row this is and who made it, which a draft of it has its own of. */
    private const array STAYS = ['id', 'workspace_id', 'shadowed_by_workspace_id', 'created_at', 'created_by', 'updated_at', 'deleted_at', 'deleted_by'];

    public function __construct(private TableColumnCache $schema = new TableColumnCache) {}

    /** @param  class-string<Model>  $modelClass */
    public static function handles(string $modelClass): bool
    {
        return (WorkspaceRegistry::all()[$modelClass] ?? null)?->rule->updatesLive ?? false;
    }

    public function publish(Model $draft, Model $live): void
    {
        $this->save($live, $draft->getAttributes());
        $this->bringContent($draft, $live);
        $this->retire($draft, $live);
    }

    /** Drops a draft. What was moved onto it, such as a page drafted with it, goes back to the live row. */
    public function discard(Model $draft, Model $live): void
    {
        $this->save($draft, $live->getAttributes());
        $this->retire($draft, $live);
    }

    /**
     * Gives the live rows of a release what they said when that release was last live.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<int, int>  $targetIds
     * @return array<int, array<string, mixed>> what each changed row said until now, by its id
     */
    public function restore(Version $target, string $modelClass, array $targetIds): array
    {
        $replaced = [];

        // The first release that changed a row after that wrote down what the row said until then.
        foreach ($this->changesSince($target, $modelClass, $targetIds)->orderBy('id')->get()->unique('revisionable_id') as $revision) {
            $live = $modelClass::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereKey($revision->revisionable_id)->lockForUpdate()->first();

            if ($live instanceof Model && $revision->before_payload !== null) {
                $replaced[RecordKeys::of($live)] = RecordPublishingRevisionAction::payloadFor($live);
                $this->save($live, (new $modelClass)->forceFill($this->columnsOf($live, $revision->before_payload))->getAttributes());
            }
        }

        return $replaced;
    }

    /**
     * The live rows of a release that {@see self::restore()} would change.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<int, int>  $targetIds
     * @return list<int>
     */
    public function idsToRestore(Version $target, string $modelClass, array $targetIds): array
    {
        return RecordKeys::all($this->changesSince($target, $modelClass, $targetIds)->distinct()->pluck('revisionable_id'));
    }

    /**
     * What later releases changed on the live rows of this one, since it was last live.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<int, int>  $targetIds
     * @return EloquentBuilder<PublishingRevision>
     */
    private function changesSince(Version $target, string $modelClass, array $targetIds): EloquentBuilder
    {
        $since = max($target->number, RecordKeys::int(Version::query()->where('rollback_of_version_id', $target->id)->max('number')));

        return PublishingRevision::query()
            ->where('revisionable_type', $modelClass)
            ->whereIn('revisionable_id', $targetIds)
            ->whereNotNull('before_payload')
            ->whereIn('version_id', Version::query()->where('number', '>', $since)->select('id'));
    }

    /** @param  array<string, mixed>  $values  as stored */
    private function save(Model $record, array $values): void
    {
        WorkspaceContext::runWith(null, static function () use ($record, $values): void {
            $record->setRawAttributes([...$record->getAttributes(), ...array_diff_key($values, array_flip(self::STAYS))]);
            $record->save();
        });
    }

    /** A picture the draft was given takes the place of the live one, which goes to the bin. Anything else is added. */
    private function bringContent(Model $draft, Model $live): void
    {
        $rows = new ReferenceRows($this->schema);

        foreach (RecordReferences::for($draft::class, ReferenceKind::Content) as $reference) {
            if (! $rows->exists($reference)) {
                continue;
            }

            $brought = $rows->rowsAt($reference, $draft, $draft->getKey())->get();

            if ($brought->isEmpty()) {
                continue;
            }

            $places = $reference->place === null || $reference->place === [] ? $rows->uniqueKeys($reference) : [$reference->place];
            $taken = $rows->placesOf($brought, $places, $reference);
            $replaced = $rows->rowKeys($rows->rowsAt($reference, $live, $live->getKey())->get()->filter(static fn (stdClass $row): bool => $rows->isTaken($row, $places, $taken, $reference)), $reference);
            $leaving = $rows->rowsAt($reference, $live, $live->getKey())->whereIn($reference->rowKey, $replaced);
            $this->schema->hasColumn($reference->tableName(), 'deleted_at') ? $leaving->update(['deleted_at' => now()]) : $leaving->delete();
            $rows->rowsAt($reference, $draft, $draft->getKey())->update([$reference->idColumn => $live->getKey()]);
        }
    }

    private function retire(Model $draft, Model $live): void
    {
        new MoveRecordReferences($this->schema)->moveLinks($live, [], [RecordKeys::of($draft)]);
        DB::table($draft->getTable())->where($draft->getKeyName(), $draft->getKey())->where(static fn (Builder $query): Builder => $query->where('workspace_id', '!=', 0))->delete();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function columnsOf(Model $record, array $payload): array
    {
        return array_filter($payload, fn (string $column): bool => $this->schema->hasColumn($record->getTable(), $column), ARRAY_FILTER_USE_KEY);
    }
}
