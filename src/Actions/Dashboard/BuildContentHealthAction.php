<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Dashboard;

use Capell\Admin\Data\Dashboard\ContentHealthData;
use Capell\Admin\Data\Dashboard\ContentHealthIssueData;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Support\Dashboard\LivePages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelData\DataCollection;

/** What can be better on the pages that visitors see, on the sites the signed-in person works on. */
final class BuildContentHealthAction
{
    use AsFake;
    use AsObject;

    public function handle(
        ?Site $site = null,
        ?Language $language = null,
        int $staleDays = 90,
    ): ContentHealthData {
        $issues = [
            $this->makeIssue('missing_meta', 'Missing meta description', $this->countWithoutDescription($site)),
            $this->makeIssue('duplicate_titles', 'Duplicate page titles', $this->countWithSharedTitle($site)),
            // Content is looked at in one language. Without one nothing was looked at, and a 0 would say that all is well.
            ...$language instanceof Language
                ? [$this->makeIssue('empty_content', 'Empty content', $this->countWithoutContent($site, $language))]
                : [],
            $this->makeIssue('stale', 'Stale pages (not updated in ' . $staleDays . ' days)', LivePages::visible($site)
                ->where((new Page)->qualifyColumn('updated_at'), '<', now()->subDays($staleDays))
                ->count()),
        ];

        return new ContentHealthData(
            issues: ContentHealthIssueData::collect($issues, DataCollection::class),
        );
    }

    /** Pages with words in at least one language, and a description in none. */
    private function countWithoutDescription(?Site $site): int
    {
        return LivePages::visible($site)
            ->whereExists($this->wordsOfThePage())
            ->whereNotExists($this->wordsOfThePage()
                ->whereNotNull('meta->description')
                ->where('meta->description', '!=', ''))
            ->count();
    }

    /** Pages that share a title with another page of the same site in the same language. */
    private function countWithSharedTitle(?Site $site): int
    {
        $page = new Page;
        $words = new Translation;
        $titled = static fn (): QueryBuilder => DB::query()->fromSub(
            LivePages::visible($site)
                ->join($words->getTable(), static fn (JoinClause $join): JoinClause => $join
                    ->on($words->qualifyColumn('translatable_id'), '=', $page->qualifyColumn('id'))
                    ->whereIn($words->qualifyColumn('translatable_type'), LivePages::pageTypes())
                    ->where($words->qualifyColumn('workspace_id'), 0)
                    ->whereNull($words->qualifyColumn('deleted_at')))
                ->whereNotNull($words->qualifyColumn('title'))
                ->where($words->qualifyColumn('title'), '!=', '')
                ->select([
                    $page->qualifyColumn('id') . ' as page_id',
                    $page->qualifyColumn('site_id'),
                    $words->qualifyColumn('language_id'),
                    $words->qualifyColumn('title'),
                ]),
            'titled',
        );

        $shared = $titled()
            ->select(['site_id', 'language_id', 'title'])
            ->groupBy(['site_id', 'language_id', 'title'])
            ->havingRaw('count(distinct page_id) > 1');

        return $titled()
            ->joinSub($shared, 'shared', static fn (JoinClause $join): JoinClause => $join
                ->on('shared.site_id', '=', 'titled.site_id')
                ->on('shared.language_id', '=', 'titled.language_id')
                ->on('shared.title', '=', 'titled.title'))
            ->distinct()
            ->count('titled.page_id');
    }

    private function countWithoutContent(?Site $site, Language $language): int
    {
        return LivePages::visible($site)
            ->whereExists($this->wordsOfThePage()
                ->where('language_id', $language->id)
                ->where(static fn (Builder $empty): Builder => $empty->whereNull('content')->orWhere('content', '')))
            ->count();
    }

    /** @return Builder<Translation> the live words of the page that the query around it looks at */
    private function wordsOfThePage(): Builder
    {
        $words = new Translation;

        return Translation::query()
            ->withoutGlobalScopes()
            ->whereColumn($words->qualifyColumn('translatable_id'), (new Page)->qualifyColumn('id'))
            ->whereIn($words->qualifyColumn('translatable_type'), LivePages::pageTypes())
            ->where($words->qualifyColumn('workspace_id'), 0)
            ->whereNull($words->qualifyColumn('deleted_at'));
    }

    private function makeIssue(string $id, string $label, int $count): ContentHealthIssueData
    {
        return new ContentHealthIssueData(
            id: $id,
            label: $label,
            count: $count,
            filterUrl: PageResource::getUrl('index'),
        );
    }
}
