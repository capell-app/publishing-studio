<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectHitDay;
use Capell\Core\Support\Activity\ActivityClickSubject;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps a page's visits, clicks and followed redirects with the page. Core counts them on the address record, and a
 * release puts another record of the same address live. What was counted on the records that left live is added to the
 * one that is live now, so it does not matter which copy of the page a visitor saw.
 */
final readonly class PageVisits
{
    private const int ROWS_AT_ONCE = 500;

    public function __construct(private TableColumnCache $schema = new TableColumnCache) {}

    /**
     * Call it inside a transaction, once the page and its addresses are live.
     *
     * @param  list<int>  $copyIds  every other copy of this same page
     * @return int how many counts changed records
     */
    public function follow(Model $page, array $copyIds): int
    {
        $addresses = PageUrl::query()
            ->withoutGlobalScopes()
            ->where('pageable_type', $page->getMorphClass())
            ->whereIn('pageable_id', [$page->getKey(), ...$copyIds])
            ->where('workspace_id', 0)
            ->get(['id', 'pageable_id', 'site_id', 'language_id', 'url', 'type', 'hit_count', 'last_hit_at', 'deleted_at']);
        $live = $addresses->whereNull('deleted_at')->where('pageable_id', $page->getKey());
        $visits = [];
        $redirects = [];

        foreach ($addresses->whereNotNull('deleted_at') as $old) {
            $new = $this->successor($old, $live);

            if (! $new instanceof PageUrl) {
                continue;
            }

            if ($old->type === null) {
                $visits[RecordKeys::of($new)][] = RecordKeys::of($old);
            } else {
                $redirects[RecordKeys::of($old)] = RecordKeys::of($new);
                $this->keepHitTotal($old, $new);
            }
        }

        $moved = $this->moveRedirectHits($redirects);

        // A site that has not run Core's migrations yet has nothing to move.
        if ($visits === [] || ! $this->schema->hasTable(new ActivityBucket()->getTable()) || ! $this->schema->hasTable(new ActivitySubjectDay()->getTable())) {
            return $moved;
        }

        $days = $this->countedDays();

        foreach ($visits as $newId => $oldIds) {
            $moved += $this->moveVisits($live->firstOrFail('id', $newId), $oldIds, $days);
        }

        return $moved;
    }

    /**
     * The live record that stands for the same address of the page: the page's own address in that language, even when
     * it reads differently now, or the same redirect. Null when there is none, or more than one could be meant.
     *
     * @param  Collection<int, PageUrl>  $live
     */
    private function successor(PageUrl $old, Collection $live): ?PageUrl
    {
        $alike = $live->filter(static fn (PageUrl $new): bool => (int) $new->site_id === (int) $old->site_id
            && (int) $new->language_id === (int) $old->language_id
            && $new->type === $old->type);
        $same = $alike->where('url', $old->url);

        return match (true) {
            $same->count() === 1 => $same->first(),
            $old->type === null && $alike->count() === 1 => $alike->first(),
            default => null,
        };
    }

    /**
     * @param  list<int>  $oldIds
     * @param  list<string>  $days
     */
    private function moveVisits(PageUrl $new, array $oldIds, array $days): int
    {
        $language = Language::query()->withoutGlobalScopes()->whereKey($new->language_id)->value('code');

        if (! is_string($language)) {
            return 0;
        }

        $newId = RecordKeys::of($new);
        $moved = 0;

        foreach ([ActivityBucketSubjectEnum::PageView, ActivityBucketSubjectEnum::Click] as $type) {
            $moved += $this->moveSubjects($this->countedOn(ActivityBucket::query()->where('site_id', $new->site_id), $language, $type, $oldIds), $newId, 'bucket_started_at', ['created_at', 'updated_at']);

            // With the days named, the database looks each one up in the index and reads no other page's counts.
            $moved += $this->moveSubjects($this->countedOn(ActivitySubjectDay::query()->where('site_id', $new->site_id)->whereIn('day', $days), $language, $type, $oldIds), $newId, 'day');
        }

        return $moved;
    }

    /**
     * The rows of the old address records.
     *
     * @template TModel of ActivityBucket|ActivitySubjectDay
     *
     * @param  Builder<TModel>  $query
     * @param  list<int>  $oldIds
     * @return Builder<TModel>
     */
    private function countedOn(Builder $query, string $language, ActivityBucketSubjectEnum $type, array $oldIds): Builder
    {
        return $query
            ->where('language', $language)
            ->where('subject_type', $type->value)
            ->where(static function (Builder $query) use ($type, $oldIds): void {
                if ($type === ActivityBucketSubjectEnum::PageView) {
                    $query->whereIn('subject_key', array_map(strval(...), $oldIds));

                    return;
                }

                foreach ($oldIds as $oldId) {
                    $query->orWhere('subject_key', 'like', ActivityClickSubject::key($oldId, '%'));
                }
            });
    }

    /**
     * @template TModel of ActivityBucket|ActivitySubjectDay
     *
     * @param  Builder<TModel>  $counted
     * @param  non-empty-string  $moment
     * @param  list<string>  $also  columns to take along
     */
    private function moveSubjects(Builder $counted, int $newId, string $moment, array $also = []): int
    {
        $identity = ['site_id', 'language', 'subject_type', 'subject_key', $moment];
        $moved = 0;

        foreach (array_chunk($counted->pluck('id')->all(), self::ROWS_AT_ONCE) as $ids) {
            // Read again under a lock on these rows alone, so a visit counted at this very moment is not lost.
            $rows = $counted->getModel()->newQuery()->whereKey($ids)->lockForUpdate()->toBase()->get(['id', ...$identity, 'count', ...$also]);
            $sums = [];

            foreach ($rows as $row) {
                $values = (array) $row;
                unset($values['id']);
                $values['subject_key'] = $this->subjectKey((string) $row->subject_key, $newId);
                $values['count'] = (int) $row->count;
                $key = $values['subject_key'] . "\0" . $values[$moment];

                if (isset($sums[$key])) {
                    $sums[$key]['count'] += $values['count'];
                } else {
                    $sums[$key] = $values;
                }
            }

            $this->add($counted->getModel(), array_values($sums), $identity, 'count');
            $counted->getModel()->newQuery()->whereKey($rows->pluck('id')->all())->delete();
            $moved += $rows->count();
        }

        return $moved;
    }

    /** @param  array<int, int>  $redirects  the record a redirect was on, and the one it is on now */
    private function moveRedirectHits(array $redirects): int
    {
        $table = new RedirectHitDay()->getTable();

        if ($redirects === [] || ! $this->schema->hasTable($table)) {
            return 0;
        }

        $moved = 0;

        foreach (array_chunk($redirects, self::ROWS_AT_ONCE, true) as $chunk) {
            $sums = [];
            $read = [];

            foreach (RedirectHitDay::query()->whereIn('page_url_id', array_keys($chunk))->lockForUpdate()->toBase()->get(['page_url_id', 'day', 'hits']) as $row) {
                $oldId = RecordKeys::int($row->page_url_id);
                $newId = $chunk[$oldId];
                $read[$oldId][] = $row->day;
                $key = $newId . "\0" . $row->day;
                $sums[$key] ??= ['page_url_id' => $newId, 'day' => $row->day, 'hits' => 0];
                $sums[$key]['hits'] += (int) $row->hits;
                $moved++;
            }

            foreach (array_chunk(array_values($sums), self::ROWS_AT_ONCE) as $rows) {
                $this->add(new RedirectHitDay, $rows, ['page_url_id', 'day'], 'hits');
            }

            // Only the days read above: PostgreSQL lets a first hit of another day in between.
            foreach ($read as $oldId => $days) {
                RedirectHitDay::query()->where('page_url_id', $oldId)->whereIn('day', $days)->toBase()->delete();
            }
        }

        return $moved;
    }

    /** The copy took the total along when it was made, so the higher of the two is the whole of it. */
    private function keepHitTotal(PageUrl $old, PageUrl $new): void
    {
        if ((int) $old->hit_count <= (int) $new->hit_count) {
            return;
        }

        PageUrl::query()->withoutGlobalScopes()->whereKey($new->getKey())->toBase()->update([
            'hit_count' => $old->hit_count,
            'last_hit_at' => $old->last_hit_at,
        ]);
        $new->setRawAttributes([...$new->getAttributes(), 'hit_count' => $old->hit_count]);
    }

    /**
     * Writes the rows, and adds to the count where the live record has one for the same moment.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  non-empty-list<non-empty-string>  $identity
     */
    private function add(Model $model, array $rows, array $identity, string $count): void
    {
        if ($rows === []) {
            return;
        }

        $grammar = $model->getConnection()->getQueryGrammar();
        $column = $grammar->wrap($count);
        $offered = match (CapellDatabase::for($model->getConnection())->family()) {
            DatabaseFamily::MySql, DatabaseFamily::MariaDb => 'values(' . $column . ')',
            // Not wrapped as a table's name, which would give it the connection's prefix.
            default => 'excluded.' . $column,
        };

        // Only column names of the model itself reach this fragment.
        $model->newQuery()->toBase()->upsert($rows, $identity, [
            $count => SqlFragment::raw($grammar->wrap($model->getTable() . '.' . $count) . ' + ' . $offered)->expression(),
        ]);
    }

    private function subjectKey(string $key, int $newId): string
    {
        $click = ActivityClickSubject::parse($key);

        return $click === null ? (string) $newId : ActivityClickSubject::storableKey($newId, $click['name']);
    }

    /**
     * Every day from the first one that has a count. The table's index starts with the day.
     *
     * @return list<string>
     */
    private function countedDays(): array
    {
        $first = ActivitySubjectDay::query()->toBase()->min('day');

        if (! is_string($first)) {
            return [];
        }

        $today = CarbonImmutable::now('UTC')->startOfDay();
        $days = [];

        for ($day = CarbonImmutable::parse($first, 'UTC')->startOfDay(); $day->lessThanOrEqualTo($today); $day = $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }
}
