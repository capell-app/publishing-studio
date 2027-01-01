<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Support\PageVisits;
use Capell\PublishingStudio\Support\PageWords;
use Capell\PublishingStudio\Support\RecordIdentity;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordTree;
use Capell\PublishingStudio\Support\RecordUuidResolver;
use Capell\PublishingStudio\Support\SettledSettings;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Capell\PublishingStudio\WorkspaceRegistry;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Puts one copy of a record where another was, before the old copy leaves
 * live. One instance serves one publish or rollback: call {@see self::finish()}
 * when every record has been switched.
 */
final class SwitchLiveCopy
{
    private readonly MoveRecordReferences $references;

    private readonly RecordIdentity $identity;

    private readonly ContentHistory $history;

    /** @var array<class-string<Model>, array<int, int>> replaced id to new id */
    private array $replaced = [];

    /** @var array<class-string<Model>, array<string, array<string, list<int>>>> */
    private array $brought = [];

    /** @var array<class-string<Model>, array<int, array{had?: array<string, list<int>>, elsewhere?: array<string, list<int>>}>> */
    private array $left = [];

    /** @var array<int, CarbonInterface|null> live addresses that a draft in the workspace being published has a copy of, with when each last changed */
    private array $copiedAddresses = [];

    /** @var list<array{Pageable<covariant Model>&Model, array<int, string>}> pages published, with the live address each one had until then */
    private array $leftAddresses = [];

    /** @var array<class-string<Model>, true> trees with a row that changed places */
    private array $trees = [];

    /** @var list<array{Model, list<int>}> pages that changed places, with their other copies */
    private array $pages = [];

    /** @var list<array{Model, Version, list<int>}> pages a rollback restored, with their other copies */
    private array $restoredPages = [];

    public function __construct(private readonly TableColumnCache $schema = new TableColumnCache)
    {
        $this->references = new MoveRecordReferences($schema);
        $this->identity = new RecordIdentity($schema);
        $this->history = new ContentHistory;
    }

    /** Called before anything of the workspace goes live, which clears the marks that say what is its own. */
    public function startPublishing(int $workspaceId): void
    {
        $addresses = PageUrl::query()->withoutGlobalScopes()->where('workspace_id', 0)->where('shadowed_by_workspace_id', $workspaceId)->get(['id', 'updated_at']);
        $this->copiedAddresses = [];

        foreach ($addresses as $address) {
            $changedAt = $address->getAttribute('updated_at');
            $this->copiedAddresses[RecordKeys::of($address)] = $changedAt instanceof CarbonInterface ? $changedAt : null;
        }
    }

    public function publish(Model $draft, Model $live): void
    {
        // Publishing a removal: everything stays with the copy that a rollback would bring back.
        if (($draft->getAttributes()['deleted_at'] ?? null) !== null || ! $this->replacesLive($draft)) {
            return;
        }

        SettledSettings::settle($draft, $live, isRestore: false);

        if ($draft instanceof Pageable) {
            $this->leftAddresses[] = [$draft, new PageWords()->publish($draft, $live, $this->copiedAddresses)];
        }

        ApprovalRequest::endOnceReplaced($live, by: $draft);
        $this->writeDownContent($live);
        $uuid = RecordUuidResolver::resolve($draft);
        $earlierIds = $this->identity->otherVersions($live);
        $decided = $uuid === null ? [] : new WorkspaceForkRevisions($this->schema)->decidedContent(RecordKeys::int($draft->getAttribute('workspace_id')), $uuid);
        $brought = $this->references->onPublish($draft, $live, $earlierIds, $decided);
        $this->followWords($draft);
        $this->remember($draft, [RecordKeys::of($live), ...$earlierIds]);

        if ($uuid !== null && $brought !== []) {
            $this->brought[$draft::class][$uuid] = $brought;
        }
    }

    /** @param  list<Model>  $current  the copies that are live now */
    public function restore(Model $target, array $current, Version $version): void
    {
        if ($current === [] || ! $this->replacesLive($target)) {
            return;
        }

        $currentIds = array_map(RecordKeys::of(...), $current);
        $otherIds = $this->identity->otherVersions($target);
        SettledSettings::settle($target, $current[0], isRestore: true);

        if ($target instanceof Pageable) {
            foreach ($current as $live) {
                new PageWords()->restore($target, $live, $version, $otherIds);
            }

            $this->restoredPages[] = [$target, $version, array_values(array_unique([...$currentIds, ...$otherIds]))];
        }

        foreach ($current as $live) {
            ApprovalRequest::endOnceReplaced($live, by: $target);
        }

        $content = $this->history->whenLastLive($target::class, RecordKeys::of($target), RecordUuidResolver::resolve($target) ?? '');
        array_walk($current, $this->writeDownContent(...));
        $this->references->onRollback($target, $current, array_values(array_diff($otherIds, $currentIds)), $content);
        $this->followWords($target);
        $this->remember($target, [...$currentIds, ...$otherIds]);
    }

    /**
     * Rewrites the ids kept inside JSON for every record switched, numbers the trees again, settles the addresses of
     * the pages restored and published, and keeps their visits with them.
     *
     * @return array<string, array<int|string, mixed>> what the release's manifest has to remember about content
     */
    public function finish(): array
    {
        $this->references->moveJson($this->replaced);
        array_map(new RecordTree($this->schema)->renumber(...), array_keys($this->trees));

        foreach ($this->restoredPages as [$page, $version, $otherIds]) {
            new PageWords()->settleAddresses($page, $version, $otherIds);
        }

        foreach ($this->leftAddresses as [$page, $left]) {
            new PageWords()->forward($page, $left);
        }

        foreach ($this->pages as [$page, $otherIds]) {
            new PageVisits($this->schema)->follow($page, $otherIds);
        }

        return array_filter([Version::BROUGHT_WITH_DRAFT => $this->brought, Version::CONTENT_LEFT => $this->left]);
    }

    /** Notes what a copy has just before it leaves live, and what the record's other copies and drafts have. */
    private function writeDownContent(Model $live): void
    {
        $id = RecordKeys::of($live);
        $uuid = RecordUuidResolver::resolve($live);
        $otherIds = $uuid === null ? [] : RecordKeys::all(DB::table($live->getTable())->where('uuid', $uuid)->where('id', '!=', $id)->pluck('id'));

        // An empty note still says that this copy was replaced by a release that writes one.
        $this->left[$live::class][$id] = array_filter(['had' => $this->references->contentOf($live, [$id]), 'elsewhere' => $this->references->contentOf($live, $otherIds)]);
    }

    /** @param  list<int>  $replacedIds */
    private function remember(Model $live, array $replacedIds): void
    {
        foreach ($replacedIds as $replacedId) {
            $this->replaced[$live::class][$replacedId] = RecordKeys::of($live);
        }

        if ($live instanceof Pageable) {
            $this->pages[] = [$live, array_values(array_unique($replacedIds))];
        }

        if (RecordTree::isTree($live::class)) {
            $this->trees[$live::class] = true;
        }
    }

    private function replacesLive(Model $record): bool
    {
        // A type registered without a rule is taken to replace its live copy, which is what its uuid says.
        return (WorkspaceRegistry::all()[$record::class] ?? null)?->rule->replacesLive ?? true;
    }

    /** Property values in one language name that language's words, and the copy may have brought its own. */
    private function followWords(Model $record): void
    {
        [$values, $translations] = [TableName::resolve('page_property_values'), TableName::resolve('translations')];

        if (! $this->schema->hasColumn($values, 'translation_id') || $record->getTable() !== TableName::resolve('pages')) {
            return;
        }

        $elsewhere = DB::table($values)->join($translations, $translations . '.id', '=', $values . '.translation_id')
            ->where($values . '.page_id', $record->getKey())
            ->where($translations . '.translatable_id', '!=', $record->getKey())
            ->get([$values . '.id', $translations . '.language_id']);

        foreach ($elsewhere as $value) {
            $own = DB::table($translations)->where('translatable_type', $record->getMorphClass())->where('translatable_id', $record->getKey())
                ->where('language_id', $value->language_id)->whereNull('deleted_at')->orderByDesc('workspace_id')->value('id');

            if ($own !== null) {
                DB::table($values)->where('id', $value->id)->update(['translation_id' => $own]);
            }
        }
    }
}
