<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\TableColumnCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Tells whether publishing a draft would undo what someone did on the live site to a row the draft has its own copy of.
 * Only rows of a reference that is {@see RecordReference::comparedBy()} something are looked at.
 */
final readonly class ComparedRows
{
    /** A row noted without this, or by an older version, is not compared. */
    private const string MARK = 'row:';

    private ReferenceRows $rows;

    public function __construct(TableColumnCache $schema = new TableColumnCache)
    {
        $this->rows = new ReferenceRows($schema);
    }

    /** What a live row says now, and which row of the draft is its copy. Null when it has nothing to compare. */
    public static function note(RecordReference $reference, stdClass $live, int $copyKey): ?string
    {
        return $reference->comparedBy === [] ? null : self::MARK . self::says($reference, $live) . ':' . $copyKey;
    }

    /**
     * The note after something other than an edit changed the row, or null when it says something else already.
     */
    public static function followed(string $note, RecordReference $reference, stdClass $before, stdClass $after): ?string
    {
        [$said, $copyKey] = self::read($note) ?? [null, 0];

        return $said === self::says($reference, $before) ? self::note($reference, $after, $copyKey) : null;
    }

    /**
     * The same note for a copy of the draft.
     *
     * @param  array<int, int>  $keys  the row the copy has for each of the draft's rows; one it has none for was removed in the draft
     */
    public static function forCopy(string $note, array $keys): string
    {
        $read = self::read($note);

        return $read === null ? $note : self::MARK . $read[0] . ':' . ($keys[$read[1]] ?? 0);
    }

    /** @return list<RecordReference> the ones whose rows are compared, in this table */
    public static function ofTable(string $table): array
    {
        return array_values(array_filter(RecordReferences::shared(), static fn (RecordReference $reference): bool => $reference->table === $table && $reference->comparedBy !== []));
    }

    /** @param  array<string, array<int, string>>  $notes  by reference name and live row key */
    public function loseLiveEdits(Model $record, mixed $liveId, mixed $draftId, array $notes, bool $lock = false): bool
    {
        foreach ($this->compared($record, $notes) as $reference) {
            $live = $this->rows->rowsAt($reference, $record, $liveId)->when($lock, static fn ($query) => $query->lockForUpdate())->get()->keyBy($reference->rowKey);
            $draft = $this->rows->rowsAt($reference, $record, $draftId)->get()->keyBy($reference->rowKey);

            foreach ($notes[$reference->name()] as $key => $note) {
                [$said, $copyKey] = self::read($note) ?? [null, 0];

                if ($said === null) {
                    continue;
                }

                $liveRow = $this->nowFor($reference, $key, $live);
                $copy = $draft->get($copyKey);

                $isLost = $liveRow instanceof stdClass
                    ? self::says($reference, $liveRow) !== $said && (! $copy instanceof stdClass || self::says($reference, $copy) !== self::says($reference, $liveRow))
                    // Removed on the live site: the draft's copy would bring it back.
                    : $copy instanceof stdClass;

                if ($isLost) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What the live rows say, for a person to agree to replace.
     *
     * @return array<string, array<int, string>>
     */
    public function liveState(Model $record, mixed $liveId, bool $lock = false): array
    {
        $state = [];

        foreach ($this->compared($record) as $reference) {
            $rows = $this->rows->rowsAt($reference, $record, $liveId)->orderBy($reference->rowKey)->when($lock, static fn ($query) => $query->lockForUpdate())->get();
            $state[$reference->name()] = $rows->mapWithKeys(static fn (stdClass $row): array => [(int) $row->{$reference->rowKey} => self::says($reference, $row)])->all();
        }

        return array_filter($state);
    }

    /**
     * The notes once a person decided that the draft may replace what is live now.
     *
     * @param  array<string, array<int, string>>  $notes
     * @return array<string, array<int, string|null>>
     */
    public function agreed(Model $record, mixed $liveId, array $notes): array
    {
        $agreed = [];

        foreach ($this->compared($record, $notes) as $reference) {
            $live = $this->rows->rowsAt($reference, $record, $liveId)->get()->keyBy($reference->rowKey);

            foreach ($notes[$reference->name()] as $key => $note) {
                $read = self::read($note);
                $row = $this->nowFor($reference, $key, $live);
                $agreed[$reference->name()][$key] = $read !== null && $row instanceof stdClass ? self::note($reference, $row, $read[1]) : null;
            }
        }

        return $agreed;
    }

    /** @return array{string, int}|null */
    private static function read(string $note): ?array
    {
        // A fixed-length column can hand it back with spaces after it.
        return str_starts_with($note, self::MARK)
            ? [explode(':', $note)[1], RecordKeys::int(trim(explode(':', $note)[2] ?? ''))]
            : null;
    }

    private static function says(RecordReference $reference, stdClass $row): string
    {
        return hash('xxh128', json_encode(array_map(static function (string $column) use ($row): mixed {
            $value = $row->{$column} ?? null;
            $decoded = is_string($value) ? json_decode($value, true) : $value;

            // Saving a row without settings stores an empty list, and a database may keep keys in another order.
            return is_array($decoded) ? self::sorted($decoded) : (is_scalar($value) ? (string) $value : null);
        }, $reference->comparedBy), JSON_THROW_ON_ERROR));
    }

    /** @param  array<array-key, mixed>  $value */
    private static function sorted(array $value): mixed
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value === [] ? null : array_map(static fn (mixed $item): mixed => is_array($item) ? self::sorted($item) : $item, $value);
    }

    /**
     * The row itself, or the one another release put in its place.
     *
     * @param  Collection<array-key, stdClass>  $live
     */
    private function nowFor(RecordReference $reference, int $key, Collection $live): ?stdClass
    {
        $row = $live->get($key);

        if ($row instanceof stdClass) {
            return $row;
        }

        $was = DB::table($reference->tableName())->where($reference->rowKey, $key)->first();
        $places = $this->rows->uniqueKeys($reference);
        $at = $was instanceof stdClass ? $this->rows->keyAt($was, $places, $this->rows->placesOf($live->values(), $places, $reference), $reference) : null;

        return $at === null ? null : $live->get($at);
    }

    /**
     * @param  array<string, array<int, string>>|null  $notes
     * @return list<RecordReference>
     */
    private function compared(Model $record, ?array $notes = null): array
    {
        return array_values(array_filter(
            RecordReferences::for($record::class, ReferenceKind::Content),
            fn (RecordReference $reference): bool => $reference->comparedBy !== [] && ($notes === null || isset($notes[$reference->name()])) && $this->rows->exists($reference),
        ));
    }
}
