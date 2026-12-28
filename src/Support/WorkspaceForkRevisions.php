<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\References\ComparedRows;
use Capell\PublishingStudio\References\RecordReference;
use Capell\PublishingStudio\References\UpdateLiveRow;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;
use Stringable;

/**
 * Per-row optimistic concurrency for workspaces.
 *
 * When a workspace forks a live row, the live row's stored state is
 * fingerprinted and recorded against the workspace. Before publish, the live
 * row is fingerprinted again: any difference means live was edited outside
 * the workspace (directly, by an import, or by another tool) and publishing
 * would silently overwrite that edit, so it is reported as a conflict.
 *
 * Rows carrying a `uuid` are tracked by it, because those are the rows the
 * publisher replaces on live. The words of a record live in its translations,
 * which have no uuid and can change without the record's own row changing, so
 * each language is tracked beside the row under `{type}:{id}:{language}`.
 */
final class WorkspaceForkRevisions
{
    public const string TABLE = 'workspace_fork_revisions';

    /**
     * Columns that move without anyone editing the record: bookkeeping that
     * the workspace flow itself writes, and analytics counters.
     *
     * @var list<string>
     */
    private const array IGNORED_COLUMNS = [
        'updated_at',
        'workspace_id',
        'shadowed_by_workspace_id',
        'last_hit_at',
    ];

    /**
     * Where a page or section stands in the tree. Adding or moving any other one renumbers it, so this says nothing
     * about an edit. Its parent does.
     *
     * @var list<string>
     */
    private const array TREE_COLUMNS = ['_lft', '_rgt', 'depth'];

    /** Before the name of a content reference, on the rows that say which live content a draft has a copy of or removed. */
    private const string CONTENT = 'content:';

    /**
     * Columns of a translation that say who holds the words or when they
     * moved, not what they say.
     *
     * @var list<string>
     */
    private const array IGNORED_WORD_COLUMNS = [
        'id',
        'language_id',
        'translatable_type',
        'translatable_id',
        'source_fingerprints',
        'created_at',
        'created_by',
        'updated_by',
        'deleted_at',
        'deleted_by',
    ];

    /** Stands in for the language on the row that says a record's words were recorded at all. */
    private const string WORDS_RECORDED = '*';

    private readonly LiveOwner $liveOwner;

    public function __construct(private readonly TableColumnCache $schema = new TableColumnCache)
    {
        $this->liveOwner = new LiveOwner($schema);
    }

    /**
     * Record the live row's state at fork time. The first fork wins: a later
     * re-fork of the same row by the same workspace keeps the original
     * baseline so edits made in between are still detected.
     *
     * @param  Model|null  $draft  the workspace's own row, for a type that has no uuid to match the two by
     */
    public function recordFork(Model $liveRecord, Workspace $workspace, ?Model $draft = null): void
    {
        if ($liveRecord instanceof Translation) {
            $this->recordWords($liveRecord, $workspace);

            return;
        }

        if ($draft instanceof Model && UpdateLiveRow::handles($liveRecord::class)) {
            $row = $this->liveRowByKey($liveRecord);

            if ($row !== null) {
                $this->recordUpdate($workspace->id, $liveRecord, $draft, $this->fingerprint($row));
            }

            return;
        }

        $uuid = $liveRecord->getAttributes()['uuid'] ?? null;

        if (! is_string($uuid) || $uuid === '' || ! $this->available()) {
            return;
        }

        $row = $this->liveRowByKey($liveRecord);

        if ($row === null) {
            return;
        }

        $inserted = DB::table(TableName::resolve(self::TABLE))->insertOrIgnore([
            'workspace_id' => $workspace->id,
            'draftable_type' => $liveRecord::class,
            'draftable_uuid' => $uuid,
            'live_key' => $this->stringValue($liveRecord->getKey()),
            'fingerprint' => $this->fingerprint($row),
            'live_updated_at' => $row['updated_at'] ?? null,
            'created_at' => CarbonImmutable::now(),
        ]);

        // A draft that already has a baseline may predate recorded words. Recording
        // them now would accept every live change made since it was started.
        if ($inserted > 0) {
            $this->recordOwnerWords($workspace, $liveRecord::class, $liveRecord->getKey());
        }
    }

    /**
     * Notes which live row a draft changes when it is published, and what that row says now. The live row's id stands where
     * another type has its uuid.
     */
    public function recordUpdate(int $workspaceId, Model $live, Model $draft, string $fingerprint): void
    {
        if (! $this->available()) {
            return;
        }

        DB::table(TableName::resolve(self::TABLE))->insertOrIgnore([
            'workspace_id' => $workspaceId,
            'draftable_type' => $live::class,
            'draftable_uuid' => $this->stringValue($live->getKey()),
            'live_key' => $this->stringValue($draft->getKey()),
            'fingerprint' => $fingerprint,
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    /** @return int|null the live row {@see self::recordUpdate()} noted for this draft */
    public function notedLiveKey(int $workspaceId, Model $draft): ?int
    {
        $key = $this->available() ? DB::table(TableName::resolve(self::TABLE))->where('workspace_id', $workspaceId)
            ->where('draftable_type', $draft::class)->where('live_key', $this->stringValue($draft->getKey()))->value('draftable_uuid') : null;

        return $key === null ? null : RecordKeys::int($key);
    }

    /** @param  class-string<Model>  $modelClass */
    public function baselineOf(int $workspaceId, string $modelClass, string $key): ?string
    {
        $fingerprint = $this->available() ? DB::table(TableName::resolve(self::TABLE))->where('workspace_id', $workspaceId)
            ->where('draftable_type', $modelClass)->where('draftable_uuid', $key)->value('fingerprint') : null;

        return is_string($fingerprint) ? $fingerprint : null;
    }

    /**
     * Record what one live translation says at the moment a workspace takes a
     * copy of it, replacing what was recorded for that language before.
     */
    public function recordWords(Translation $liveTranslation, Workspace $workspace): void
    {
        if (! $this->available()) {
            return;
        }

        $row = $this->liveRowByKey($liveTranslation);

        if ($row !== null) {
            $this->storeWords($workspace, $row);
        }
    }

    /**
     * Accept the current live state as the new baseline (the editor chose to
     * keep the workspace version after reviewing the live change).
     *
     * @param  class-string<Model>  $modelClass
     */
    public function rebaseline(Workspace $workspace, string $modelClass, string $uuid): void
    {
        if (! $this->available()) {
            return;
        }

        $live = $this->liveRow($modelClass, $uuid);

        if ($live !== null && UpdateLiveRow::handles($modelClass)) {
            DB::table(TableName::resolve(self::TABLE))->where('workspace_id', $workspace->id)->where('draftable_type', $modelClass)
                ->where('draftable_uuid', $uuid)->update(['fingerprint' => $this->fingerprint($live)]);

            return;
        }

        $this->forget($workspace, $modelClass, $uuid);

        if ($live === null) {
            return;
        }

        if ($modelClass === Translation::class) {
            // Under the draft's own key: the live words may sit on a newer copy of their record.
            $this->storeWords($workspace, $live, $uuid);

            return;
        }

        $keyName = (new $modelClass)->getKeyName();

        DB::table(TableName::resolve(self::TABLE))->insert([
            'workspace_id' => $workspace->id,
            'draftable_type' => $modelClass,
            'draftable_uuid' => $uuid,
            'live_key' => $this->stringValue($live[$keyName] ?? ''),
            'fingerprint' => $this->fingerprint($live),
            'live_updated_at' => $live['updated_at'] ?? null,
            'created_at' => CarbonImmutable::now(),
        ]);

        $this->recordOwnerWords($workspace, $modelClass, $live[$keyName] ?? null);

        $agreed = new ComparedRows($this->schema)->agreed(new $modelClass, $live[$keyName] ?? null, $this->contentNotes($workspace->id, $uuid));

        foreach ($agreed as $name => $notes) {
            DB::table(TableName::resolve(self::TABLE))->where('workspace_id', $workspace->id)->where('draftable_type', self::CONTENT . $name)
                ->whereIn('draftable_uuid', array_map(static fn (int $key): string => $uuid . ':' . $key, array_keys($notes)))->delete();
        }

        $this->recordContent($workspace->id, $uuid, $agreed);
    }

    /**
     * A live row now refers to another copy of some record, which is not an
     * edit: a baseline that matched the row still matches it.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function followMovedReference(string $modelClass, array $before, array $after): void
    {
        $isTranslation = $modelClass === Translation::class;
        $key = $isTranslation ? $this->wordsKey($before) : $this->stringValue($before[UpdateLiveRow::handles($modelClass) ? 'id' : 'uuid'] ?? '');

        if ($key === '' || (int) $this->stringValue($before['workspace_id'] ?? 0) !== 0 || ! $this->available()) {
            return;
        }

        DB::table(TableName::resolve(self::TABLE))
            ->where('draftable_type', $modelClass)
            ->where('draftable_uuid', $key)
            ->whereIn('fingerprint', $isTranslation ? [$this->wordsFingerprint($before)] : $this->fingerprints($before))
            ->update(['fingerprint' => $isTranslation ? $this->wordsFingerprint($after) : $this->fingerprint($after)]);
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function forget(Workspace $workspace, string $modelClass, string $uuid): void
    {
        if (! $this->available()) {
            return;
        }

        DB::table(TableName::resolve(self::TABLE))
            ->where('workspace_id', $workspace->id)
            ->where('draftable_type', $modelClass)
            ->where('draftable_uuid', $uuid)
            ->delete();

        if ($modelClass === Translation::class || UpdateLiveRow::handles($modelClass)) {
            return;
        }

        $live = $this->liveRowByUuid($modelClass, $uuid);

        if ($live === null) {
            return;
        }

        $prefix = $this->ownerKey($modelClass, $live[(new $modelClass)->getKeyName()] ?? null);
        $recorded = array_filter(
            array_keys($this->baselines($workspace, Translation::class)),
            static fn (string $key): bool => str_starts_with($key, $prefix),
        );

        DB::table(TableName::resolve(self::TABLE))
            ->where('workspace_id', $workspace->id)
            ->where('draftable_type', Translation::class)
            ->whereIn('draftable_uuid', array_values($recorded))
            ->delete();
    }

    public function forgetWorkspace(Workspace $workspace): void
    {
        if (! $this->available()) {
            return;
        }

        DB::table(TableName::resolve(self::TABLE))->where('workspace_id', $workspace->id)->delete();
    }

    /**
     * Copy every fork baseline from one workspace to another, so a cloned
     * workspace keeps detecting live edits made since the original fork.
     */
    public function copy(Workspace $source, Workspace $target): void
    {
        if (! $this->available()) {
            return;
        }

        $now = CarbonImmutable::now();

        DB::table(TableName::resolve(self::TABLE))
            ->where('workspace_id', $source->id)
            // Copied with the content itself, which has rows of its own in the clone.
            ->where('draftable_type', 'not like', self::CONTENT . '%')
            ->orderBy('id')
            ->get()
            ->each(static function (object $record) use ($target, $now): void {
                DB::table(TableName::resolve(self::TABLE))->insertOrIgnore([
                    'workspace_id' => $target->id,
                    'draftable_type' => $record->draftable_type,
                    'draftable_uuid' => $record->draftable_uuid,
                    'live_key' => $record->live_key,
                    'fingerprint' => $record->fingerprint,
                    'live_updated_at' => $record->live_updated_at,
                    'created_at' => $now,
                ]);
            });
    }

    /**
     * The uuids of the workspace's rows whose live counterpart changed since
     * the fork. Workspace rows with no recorded baseline (forked before
     * baselines existed) fall back to comparing the live row's `updated_at`
     * with the workspace row's own `created_at`, its fork time. The words of
     * such a row are judged the same way, language by language.
     *
     * A translation forked without its record has no uuid and is named by its
     * `{type}:{id}:{language}` key instead, and a row of a type whose live row
     * keeps its id by that id.
     *
     * @param  class-string<Model>  $modelClass
     * @return array<array-key, list<string>> by uuid what differs: `layout`, `settings`, `text` or `items`; nothing where the record's own name says it
     */
    public function conflicts(Workspace $workspace, string $modelClass, bool $lockLive = false): array
    {
        if ($modelClass === Translation::class) {
            return array_fill_keys($this->conflictingLoneTranslations($workspace, $lockLive), []);
        }

        if (UpdateLiveRow::handles($modelClass)) {
            return array_fill_keys($this->conflictingUpdates($workspace, $modelClass, $lockLive), []);
        }

        $model = new $modelClass;
        $table = $model->getTable();
        if (! $this->schema->hasTable($table) || ! $this->schema->hasColumn($table, 'uuid')) {
            return [];
        }

        $keyName = $model->getKeyName();
        $hasCreatedAt = $this->schema->hasColumn($table, 'created_at');
        $hasDeletedAt = $this->schema->hasColumn($table, 'deleted_at');
        $hasLayout = $this->schema->hasColumn($table, 'layout_id');
        $workspaceRows = DB::table($table)
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('uuid')
            ->get([$keyName, 'uuid', ...($hasLayout ? ['layout_id'] : []), ...($hasCreatedAt ? ['created_at'] : []), ...($hasDeletedAt ? ['deleted_at'] : [])]);

        if ($workspaceRows->isEmpty()) {
            return [];
        }

        $baselines = $this->baselines($workspace, $modelClass);
        $recordedWords = $this->baselines($workspace, Translation::class);

        $conflicts = [];

        foreach ($workspaceRows as $workspaceRow) {
            $uuid = (string) $workspaceRow->uuid;
            $live = $this->liveRowByUuid($modelClass, $uuid, $lockLive);
            $baseline = $baselines[$uuid] ?? null;

            if ($live === null) {
                // Removed from live since: publishing the draft would bring it back.
                if (is_string($baseline) || ($hasDeletedAt && $this->wasLive($table, $uuid))) {
                    $conflicts[$uuid] ??= [];
                }

                continue;
            }

            $forkedAt = $hasCreatedAt ? $workspaceRow->created_at : null;
            $forkedAt ??= $workspace->updated_at;

            $rowChanged = is_string($baseline)
                ? ! $this->matches($baseline, $live)
                : $this->updatedAfter($live['updated_at'] ?? null, $forkedAt);

            // Only its layout, when the live row is what it was apart from that.
            $isOtherLayout = $rowChanged && $hasLayout && is_string($baseline) && $this->matches($baseline, [...$live, 'layout_id' => $workspaceRow->layout_id]);
            $itemsChanged = new ComparedRows($this->schema)->loseLiveEdits($model, $live[$keyName] ?? null, $workspaceRow->{$keyName}, $this->contentNotes($workspace->id, $uuid), $lockLive);
            $wordsChanged = $this->wordsConflict(
                workspace: $workspace,
                modelClass: $modelClass,
                liveId: $live[$keyName] ?? null,
                draftId: $workspaceRow->{$keyName},
                removesRecord: $hasDeletedAt && $workspaceRow->deleted_at !== null,
                recorded: $recordedWords,
                forkedAt: $forkedAt,
                lockLive: $lockLive,
            );

            $differs = array_keys(array_filter(['settings' => $rowChanged && ! $isOtherLayout, 'text' => $wordsChanged, 'layout' => $isOtherLayout, 'items' => $itemsChanged]));

            if ($differs !== []) {
                $conflicts[$uuid] = array_values(array_unique([...$conflicts[$uuid] ?? [], ...$differs]));
            }
        }

        return $conflicts;
    }

    /**
     * What live says now for each conflicting record: its row and its words in
     * every language. The person who agrees to replace these agrees to this
     * state, so a later change to any of them is a new conflict.
     *
     * @param  array<class-string<Model>, array<int, string>>  $conflicts
     */
    public function liveState(array $conflicts, bool $lockLive = false): string
    {
        $state = [];

        foreach ($conflicts as $modelClass => $uuids) {
            foreach ($uuids as $uuid) {
                $live = $this->liveRow($modelClass, $uuid, $lockLive);
                $isTranslation = $modelClass === Translation::class;

                $state[$modelClass . '|' . $uuid] = $live === null ? null : [
                    $isTranslation ? $this->wordsFingerprint($live) : $this->fingerprint($live),
                    $isTranslation ? [] : array_map(
                        $this->wordsFingerprint(...),
                        $this->translations($this->ownerMorph($modelClass), $live[(new $modelClass)->getKeyName()] ?? null, 0, $lockLive),
                    ),
                    $isTranslation ? [] : new ComparedRows($this->schema)->liveState(new $modelClass, $live[(new $modelClass)->getKeyName()] ?? null, $lockLive),
                ];
            }
        }

        ksort($state);

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function fingerprint(array $row, bool $withTreePlace = false, bool $withSettledSettings = false): string
    {
        if (! $withSettledSettings && is_string($row['meta'] ?? null)) {
            $row['meta'] = SettledSettings::without($row['meta']);
        }

        $ignored = [...self::IGNORED_COLUMNS, ...($withTreePlace || ! array_key_exists('_lft', $row) ? [] : self::TREE_COLUMNS)];
        $tracked = array_filter(
            $row,
            static fn (string $column): bool => ! in_array($column, $ignored, true)
                && ! str_ends_with($column, '_count'),
            ARRAY_FILTER_USE_KEY,
        );

        ksort($tracked);

        return hash('sha256', json_encode(
            array_map(
                fn (mixed $value): ?string => $value === null ? null : $this->stringValue($value),
                $tracked,
            ),
            JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * Records which live content a draft of a record has a copy of, or that its author removed. Publishing leaves those
     * rows with the copy it replaces, so one the draft does not have now stays removed.
     *
     * @param  array<string, array<int, string|null>>  $content  by reference name and row key, what {@see ComparedRows} noted about the row
     */
    public function recordContent(int $workspaceId, string $uuid, array $content): void
    {
        if (! $this->available()) {
            return;
        }

        foreach ($content as $name => $notes) {
            DB::table(TableName::resolve(self::TABLE))->insertOrIgnore(array_map(static fn (int $key, ?string $note): array => [
                'workspace_id' => $workspaceId,
                'draftable_type' => self::CONTENT . $name,
                'draftable_uuid' => $uuid . ':' . $key,
                'live_key' => (string) $key,
                'fingerprint' => $note ?? hash('sha256', $name . ':' . $key),
                'created_at' => CarbonImmutable::now(),
            ], array_keys($notes), array_values($notes)));
        }
    }

    /** A live row now refers to another copy of some record inside its settings, which is not an edit. */
    public function followMovedContent(RecordReference $reference, stdClass $before, stdClass $after): void
    {
        if (! $this->available()) {
            return;
        }

        foreach (DB::table(TableName::resolve(self::TABLE))->where('draftable_type', self::CONTENT . $reference->name())->where('live_key', (string) $after->id)->get(['id', 'fingerprint']) as $record) {
            $note = ComparedRows::followed((string) $record->fingerprint, $reference, $before, $after);

            if ($note !== null) {
                DB::table(TableName::resolve(self::TABLE))->where('id', $record->id)->update(['fingerprint' => $note]);
            }
        }
    }

    public function forgetContent(int $workspaceId, string $uuid): void
    {
        if (! $this->available()) {
            return;
        }

        DB::table(TableName::resolve(self::TABLE))->where('workspace_id', $workspaceId)
            ->where('draftable_type', 'like', self::CONTENT . '%')->where('draftable_uuid', 'like', $uuid . ':%')
            ->delete();
    }

    /** @return array<string, list<int>> row keys by reference name; nothing for a draft made before this was recorded */
    public function decidedContent(int $workspaceId, string $uuid): array
    {
        return array_map(array_keys(...), $this->contentNotes($workspaceId, $uuid));
    }

    /** @return array<string, array<int, string>> what {@see self::recordContent()} recorded */
    public function contentNotes(int $workspaceId, string $uuid): array
    {
        $content = [];

        if ($workspaceId === 0 || ! $this->available()) {
            return $content;
        }

        foreach (DB::table(TableName::resolve(self::TABLE))->where('workspace_id', $workspaceId)
            ->where('draftable_type', 'like', self::CONTENT . '%')->where('draftable_uuid', 'like', $uuid . ':%')
            ->get(['draftable_type', 'live_key', 'fingerprint']) as $record) {
            $content[substr((string) $record->draftable_type, strlen(self::CONTENT))][RecordKeys::int($record->live_key)] = (string) $record->fingerprint;
        }

        return $content;
    }

    /**
     * Baselines recorded by older versions hold the record's place in the tree. Called before the tree is numbered
     * again, so that open drafts do not take that for a live edit.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function forgetTreePlaces(string $modelClass): void
    {
        if (! $this->available()) {
            return;
        }

        $baselines = DB::table(TableName::resolve(self::TABLE))->where('draftable_type', $modelClass)->get(['id', 'draftable_uuid', 'fingerprint']);
        $live = DB::table((new $modelClass)->getTable())->where('workspace_id', 0)->whereNull('deleted_at')
            ->whereIn('uuid', $baselines->pluck('draftable_uuid')->unique())->get()->keyBy('uuid');

        foreach ($baselines as $baseline) {
            $row = (array) $live->get($baseline->draftable_uuid);

            if ($row !== [] && hash_equals((string) $baseline->fingerprint, $this->fingerprint($row, withTreePlace: true, withSettledSettings: true))) {
                DB::table(TableName::resolve(self::TABLE))->where('id', $baseline->id)->update(['fingerprint' => $this->fingerprint($row)]);
            }
        }
    }

    /** @param  array<string, mixed>  $live */
    private function matches(string $baseline, array $live): bool
    {
        return in_array($baseline, $this->fingerprints($live), true);
    }

    /**
     * The row's fingerprint, and those that earlier versions recorded for the same row.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function fingerprints(array $row): array
    {
        return [
            $this->fingerprint($row),
            $this->fingerprint($row, withSettledSettings: true),
            $this->fingerprint($row, withTreePlace: true, withSettledSettings: true),
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return list<string> ids of live rows that changed since the workspace drafted them
     */
    private function conflictingUpdates(Workspace $workspace, string $modelClass, bool $lockLive): array
    {
        $table = (new $modelClass)->getTable();

        if (! $this->schema->hasTable($table) || ! $this->schema->hasColumn($table, 'workspace_id')) {
            return [];
        }

        $conflicts = [];

        foreach ($modelClass::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->get() as $draft) {
            if (($draft->getAttributes()['deleted_at'] ?? null) !== null) {
                continue;
            }

            $live = new RecordIdentity($this->schema)->updatedBy($draft, $lockLive);
            $key = $live instanceof Model ? RecordKeys::of($live) : $this->notedLiveKey($workspace->id, $draft);

            if ($key === null) {
                continue;
            }

            $row = $live instanceof Model ? $this->liveRowByKey($live, $lockLive) : null;
            $baseline = $this->baselineOf($workspace->id, $modelClass, (string) $key);

            // Removed from live since: publishing the draft would bring it back.
            $isUnchanged = $row !== null && ($baseline === null
                ? ! $this->updatedAfter($row['updated_at'] ?? null, $draft->getAttributes()['created_at'] ?? null)
                : hash_equals($baseline, $this->fingerprint($row)));

            if (! $isUnchanged) {
                $conflicts[] = (string) $key;
            }
        }

        return $conflicts;
    }

    /**
     * Whether publishing a drafted record would lose words changed on live
     * since they were copied.
     *
     * Publishing replaces live words in each language the draft has its own
     * words for. A page passes its other languages on to the published copy,
     * unless this workspace removed them; any other record leaves them behind.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, string>  $recorded
     */
    private function wordsConflict(
        Workspace $workspace,
        string $modelClass,
        mixed $liveId,
        mixed $draftId,
        bool $removesRecord,
        array $recorded,
        mixed $forkedAt,
        bool $lockLive,
    ): bool {
        $morph = $this->ownerMorph($modelClass);
        $live = $this->translations($morph, $liveId, 0, $lockLive);
        $draft = $this->translations($morph, $liveId, $workspace->id)
            + $this->translations($morph, $draftId, $workspace->id)
            + $this->translations($morph, $draftId, 0);
        $keepsOtherLanguages = is_a($modelClass, Page::class, true) && ! $removesRecord;
        $prefix = $this->ownerKey($modelClass, $liveId);
        $wordsWereRecorded = isset($recorded[$prefix . self::WORDS_RECORDED]);

        foreach ($live as $languageId => $liveWords) {
            $draftWords = $draft[$languageId] ?? null;
            $shadowedBy = $liveWords['shadowed_by_workspace_id'] ?? null;

            $isReplaced = $draftWords !== null
                || ! $keepsOtherLanguages
                || (is_numeric($shadowedBy) && (int) $shadowedBy === $workspace->id);

            if (! $isReplaced) {
                continue;
            }

            $liveFingerprint = $this->wordsFingerprint($liveWords);

            // Nothing is lost when the draft says the same.
            if (! $removesRecord && $draftWords !== null && hash_equals($liveFingerprint, $this->wordsFingerprint($draftWords))) {
                continue;
            }

            $baseline = $recorded[$prefix . $languageId] ?? null;

            $changed = match (true) {
                $baseline !== null => ! hash_equals($baseline, $liveFingerprint),
                // Every language live had was recorded, so this one was added since.
                $wordsWereRecorded => true,
                default => $this->updatedAfter($liveWords['updated_at'] ?? null, $forkedAt),
            };

            if ($changed) {
                return true;
            }
        }

        // Words removed from live since: publishing the draft's copy would bring them back.
        return array_any(array_keys(array_diff_key($draft, $live)), fn (int $languageId): bool => isset($recorded[$prefix . $languageId]));
    }

    /**
     * Translations this workspace forked without forking the record they
     * belong to, as an inline-editor approval does, whose live words changed.
     *
     * @return list<string>
     */
    private function conflictingLoneTranslations(Workspace $workspace, bool $lockLive): array
    {
        $table = (new Translation)->getTable();

        if (! $this->schema->hasTable($table) || ! $this->schema->hasColumn($table, 'workspace_id')) {
            return [];
        }

        $recorded = $this->baselines($workspace, Translation::class);
        $conflicts = [];

        foreach (DB::table($table)->where('workspace_id', $workspace->id)->get() as $workspaceRow) {
            $draft = (array) $workspaceRow;
            $morph = $this->stringValue($draft['translatable_type'] ?? '');

            if ($this->isJudgedWithItsRecord($morph, $draft['translatable_id'] ?? null, $workspace)) {
                continue;
            }

            $key = $this->wordsKey($draft);
            $languageId = (int) $this->stringValue($draft['language_id'] ?? 0);
            $ownerId = $draft['translatable_id'] ?? null;
            $liveOwnerId = $this->liveOwner->currentKey($morph, $ownerId);

            // Edited again after their record was published elsewhere: only the later words can be published.
            if ($this->stringValue($liveOwnerId) !== $this->stringValue($ownerId)
                && isset($this->translations($morph, $liveOwnerId, $workspace->id)[$languageId])) {
                $conflicts[] = $key;

                continue;
            }

            $live = $this->translations($morph, $liveOwnerId, 0, $lockLive)[$languageId] ?? null;
            $baseline = $recorded[$key] ?? null;

            if ($live === null) {
                if ($baseline !== null) {
                    $conflicts[] = $key;
                }

                continue;
            }

            $liveFingerprint = $this->wordsFingerprint($live);
            $removesWords = ($draft['deleted_at'] ?? null) !== null;

            if (! $removesWords && hash_equals($liveFingerprint, $this->wordsFingerprint($draft))) {
                continue;
            }

            $changed = $baseline !== null
                ? ! hash_equals($baseline, $liveFingerprint)
                : $this->updatedAfter($live['updated_at'] ?? null, $draft['created_at'] ?? $workspace->updated_at);

            if ($changed) {
                $conflicts[] = $key;
            }
        }

        return array_values(array_unique($conflicts));
    }

    /** Whether the record a workspace translation belongs to is drafted in the same workspace. */
    private function isJudgedWithItsRecord(string $morph, mixed $ownerId, Workspace $workspace): bool
    {
        $ownerClass = Relation::getMorphedModel($morph) ?? $morph;

        if (! is_a($ownerClass, Model::class, true)) {
            return false;
        }

        $owner = new $ownerClass;
        $table = $owner->getTable();

        if (! $this->schema->hasTable($table)
            || ! $this->schema->hasColumn($table, 'uuid')
            || ! $this->schema->hasColumn($table, 'workspace_id')) {
            return false;
        }

        $uuid = DB::table($table)->where($owner->getKeyName(), $ownerId)->value('uuid');

        return $uuid !== null
            && DB::table($table)->where('workspace_id', $workspace->id)->where('uuid', $uuid)->exists();
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function recordOwnerWords(Workspace $workspace, string $modelClass, mixed $liveId): void
    {
        DB::table(TableName::resolve(self::TABLE))->insertOrIgnore([
            'workspace_id' => $workspace->id,
            'draftable_type' => Translation::class,
            'draftable_uuid' => $this->ownerKey($modelClass, $liveId) . self::WORDS_RECORDED,
            'live_key' => $this->stringValue($liveId),
            'fingerprint' => hash('sha256', ''),
            'live_updated_at' => null,
            'created_at' => CarbonImmutable::now(),
        ]);

        foreach ($this->translations($this->ownerMorph($modelClass), $liveId, 0) as $row) {
            $this->storeWords($workspace, $row);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function storeWords(Workspace $workspace, array $row, ?string $key = null): void
    {
        DB::table(TableName::resolve(self::TABLE))->updateOrInsert(
            [
                'workspace_id' => $workspace->id,
                'draftable_type' => Translation::class,
                'draftable_uuid' => $key ?? $this->wordsKey($row),
            ],
            [
                'live_key' => $this->stringValue($row[(new Translation)->getKeyName()] ?? ''),
                'fingerprint' => $this->wordsFingerprint($row),
                'live_updated_at' => $row['updated_at'] ?? null,
                'created_at' => CarbonImmutable::now(),
            ],
        );
    }

    /**
     * Empty columns are left out, so a column added by an upgrade does not
     * read as a change to every draft already in progress.
     *
     * @param  array<string, mixed>  $row
     */
    private function wordsFingerprint(array $row): string
    {
        $words = array_filter(
            array_diff_key($row, array_flip(self::IGNORED_WORD_COLUMNS)),
            static fn (mixed $value): bool => $value !== null,
        );

        if (is_string($words['meta'] ?? null)) {
            $meta = json_decode($words['meta'], true);
            $words['meta'] = is_array($meta) ? json_encode($this->sortedByKey($meta), JSON_THROW_ON_ERROR) : $words['meta'];
        }

        return $this->fingerprint($words);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function sortedByKey(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? $this->sortedByKey($item) : $item, $value);
    }

    /**
     * The words a record has in one workspace, by language.
     *
     * @return array<int, array<string, mixed>>
     */
    private function translations(string $morph, mixed $ownerId, int $workspaceId, bool $lock = false): array
    {
        $table = (new Translation)->getTable();

        if (! $this->schema->hasTable($table) || ! $this->schema->hasColumn($table, 'workspace_id')) {
            return [];
        }

        return DB::table($table)
            ->where('translatable_type', $morph)
            ->where('translatable_id', $ownerId)
            ->where('workspace_id', $workspaceId)
            ->when($this->schema->hasColumn($table, 'deleted_at'), static fn (Builder $query): Builder => $query->whereNull('deleted_at'))
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())
            ->get()
            ->mapWithKeys(static fn (object $row): array => [(int) $row->language_id => (array) $row])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function baselines(Workspace $workspace, string $modelClass): array
    {
        if (! $this->available()) {
            return [];
        }

        $baselines = [];

        foreach (DB::table(TableName::resolve(self::TABLE))
            ->where('workspace_id', $workspace->id)
            ->where('draftable_type', $modelClass)
            ->get(['draftable_uuid', 'fingerprint']) as $record) {
            $baselines[(string) $record->draftable_uuid] = (string) $record->fingerprint;
        }

        return $baselines;
    }

    /**
     * A class outside the morph map is named by its class, as an unmapped relation would store it.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function ownerMorph(string $modelClass): string
    {
        return (string) Relation::getMorphAlias($modelClass);
    }

    /** @param  class-string<Model>  $modelClass */
    private function ownerKey(string $modelClass, mixed $ownerId): string
    {
        return $this->ownerMorph($modelClass) . ':' . $this->stringValue($ownerId) . ':';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function wordsKey(array $row): string
    {
        return $this->stringValue($row['translatable_type'] ?? '')
            . ':' . $this->stringValue($row['translatable_id'] ?? '')
            . ':' . $this->stringValue($row['language_id'] ?? '');
    }

    /**
     * The live row a conflict names: by uuid, or by key for a translation.
     *
     * @param  class-string<Model>  $modelClass
     * @return array<string, mixed>|null
     */
    private function liveRow(string $modelClass, string $uuid, bool $lock = false): ?array
    {
        if ($modelClass !== Translation::class) {
            return $this->liveRowByUuid($modelClass, $uuid, $lock, column: UpdateLiveRow::handles($modelClass) ? 'id' : 'uuid');
        }

        [$morph, $ownerId, $languageId] = array_pad(explode(':', $uuid), 3, '');

        return $this->translations($morph, $this->liveOwner->currentKey($morph, $ownerId), 0, $lock)[(int) $languageId] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function liveRowByKey(Model $liveRecord, bool $lock = false): ?array
    {
        $row = DB::table($liveRecord->getTable())
            ->where($liveRecord->getKeyName(), $liveRecord->getKey())
            ->where('workspace_id', 0)
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * The live row the publisher would replace for this uuid.
     *
     * @param  class-string<Model>  $modelClass
     * @return array<string, mixed>|null
     */
    private function liveRowByUuid(string $modelClass, string $uuid, bool $lock = false, string $column = 'uuid'): ?array
    {
        $table = (new $modelClass)->getTable();

        $query = DB::table($table)
            ->where('workspace_id', 0)
            ->where($column, $uuid);

        if ($this->schema->hasColumn($table, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        $row = $query->first();

        return $row === null ? null : (array) $row;
    }

    /** Whether a record with nothing live left behind a copy that was. */
    private function wasLive(string $table, string $uuid): bool
    {
        return DB::table($table)
            ->where('workspace_id', 0)
            ->where('uuid', $uuid)
            ->whereNotNull('deleted_at')
            ->exists();
    }

    private function updatedAfter(mixed $liveUpdatedAt, mixed $forkedAt): bool
    {
        if ($liveUpdatedAt === null || $forkedAt === null) {
            return false;
        }

        $live = CarbonImmutable::parse($liveUpdatedAt instanceof DateTimeInterface ? $liveUpdatedAt->format(DATE_ATOM) : $this->stringValue($liveUpdatedAt));
        $fork = CarbonImmutable::parse($forkedAt instanceof DateTimeInterface ? $forkedAt->format(DATE_ATOM) : $this->stringValue($forkedAt));

        return $live->greaterThan($fork);
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) || $value instanceof Stringable ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function available(): bool
    {
        return Schema::hasTable(TableName::resolve(self::TABLE));
    }
}
