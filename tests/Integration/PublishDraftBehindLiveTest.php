<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Exceptions\UrlCollisionException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rebaser;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Capell\PublishingStudio\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Another workspace publishing makes every open draft older than live. A draft
 * is stopped only by what changed in its own records, never by a release that
 * has nothing to do with it.
 */
beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
});

/** @return array{page: Page, translation: Translation, language: Language} */
function livePageSaying(string $words): array
{
    $language = Language::factory()->create();
    $page = Page::factory()->create(['name' => 'Opening hours']);

    return [
        'page' => $page,
        'translation' => Translation::factory()->translatable($page)->language($language)->create(['title' => $words]),
        'language' => $language,
    ];
}

/** An approved draft of the live page as it stands now, saying these words. */
function draftOfPageSaying(Page $page, string $words): Workspace
{
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $live = currentLivePage($page);
    // One draft claims the live row at a time; a second one starts when that claim is released.
    DB::table($page->getTable())->where('id', $live->id)->update(['shadowed_by_workspace_id' => 0]);
    DB::table((new Translation)->getTable())->where('translatable_id', $live->id)->update(['shadowed_by_workspace_id' => 0]);
    $copy = (new CopyOnWriteAction)->cloneForEdit($live->fresh() ?? $live, $workspace);
    AnchorStagedPageContentAction::run($live, $copy, $workspace);
    DB::table((new Translation)->getTable())->where('workspace_id', $workspace->id)->update(['title' => $words]);

    return $workspace;
}

/** An approved workspace holding only the words of the live page, as an inline edit leaves it. */
function inlineEditOf(Translation $translation, string $words): Workspace
{
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $live = Translation::query()->withoutGlobalScopes()->findOrFail($translation->id);
    (new CopyOnWriteAction)->cloneForEdit($live->fill(['title' => $words]), $workspace);

    return $workspace;
}

function currentLivePage(Page $page): Page
{
    return Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
}

/** @return list<mixed> */
function wordsVisitorsSee(Page $page): array
{
    return array_values(DB::table((new Translation)->getTable())
        ->where('translatable_type', $page->getMorphClass())
        ->where('translatable_id', currentLivePage($page)->id)
        ->where('workspace_id', 0)
        ->whereNull('deleted_at')
        ->pluck('title')
        ->all());
}

function publishNow(Workspace $workspace, ?string $replaceLiveState = null): Version
{
    return (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true, replaceLiveState: $replaceLiveState);
}

/** What a person agrees to when they read the conflicts and choose to replace them. */
function agreedLiveState(Workspace $workspace): string
{
    $rebaser = new Rebaser;

    return $rebaser->liveState($rebaser->analyse($workspace));
}

it('publishes a draft after an unrelated workspace has published', function (): void {
    ['page' => $page] = livePageSaying('First words');
    ['page' => $unrelated] = livePageSaying('Elsewhere');
    $draft = draftOfPageSaying($page, 'Draft words');
    $release = publishNow(draftOfPageSaying($unrelated, 'Elsewhere, changed'));

    expect((new Publisher)->dryRun(Workspace::query()->findOrFail($draft->id), bypassWindow: true)->wouldPublish)->toBeTrue();

    publishNow($draft);

    expect(wordsVisitorsSee($page))->toBe(['Draft words'])
        ->and(wordsVisitorsSee($unrelated))->toBe(['Elsewhere, changed'])
        ->and($draft->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
        ->and($draft->base_version_id)->toBe($release->id);
});

it('asks before replacing a page another workspace has published since', function (bool $hasRecordedLiveState): void {
    ['page' => $page] = livePageSaying('First words');
    $draft = draftOfPageSaying($page, 'Draft words');
    $this->travel(1)->minutes();
    publishNow(draftOfPageSaying($page, 'Their words'));

    if (! $hasRecordedLiveState) {
        new WorkspaceForkRevisions()->forgetWorkspace($draft);
    }

    expect(fn (): mixed => publishNow($draft))->toThrow(LiveEditConflictException::class, 'Page “Opening hours”')
        ->and(wordsVisitorsSee($page))->toBe(['Their words']);

    publishNow($draft, agreedLiveState($draft));

    expect(wordsVisitorsSee($page))->toBe(['Draft words']);
})->with(['recorded when the draft was started' => true, 'started before live states were recorded' => false]);

it('asks before bringing back a page another workspace has removed', function (bool $hasRecordedLiveState): void {
    ['page' => $page] = livePageSaying('First words');
    $draft = draftOfPageSaying($page, 'Draft words');
    DB::table($page->getTable())->where('id', $page->id)->update(['shadowed_by_workspace_id' => 0]);
    $removal = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $removal->runInContext(fn (): mixed => (new CopyOnWriteAction)->cloneForDelete(currentLivePage($page), $removal));
    publishNow($removal);

    if (! $hasRecordedLiveState) {
        new WorkspaceForkRevisions()->forgetWorkspace($draft);
    }

    expect(fn (): mixed => publishNow($draft))->toThrow(LiveEditConflictException::class);
})->with(['recorded when the draft was started' => true, 'started before live states were recorded' => false]);

it('puts words edited on their own onto the page another workspace has published since', function (): void {
    ['page' => $page, 'translation' => $translation] = livePageSaying('First words');
    $inline = inlineEditOf($translation, 'Inline words');
    $release = draftOfPageSaying($page, 'First words');
    publishNow($release);

    expect((new Rebaser)->analyse($inline)->hasConflicts())->toBeFalse();

    publishNow($inline);

    expect(wordsVisitorsSee($page))->toBe(['Inline words']);
});

it('asks before words edited on their own replace words another workspace has published since', function (): void {
    ['page' => $page, 'translation' => $translation] = livePageSaying('First words');
    $inline = inlineEditOf($translation, 'Inline words');
    publishNow(draftOfPageSaying($page, 'Their words'));
    $agreedBeforeTheNextChange = agreedLiveState($inline);

    expect(fn (): mixed => publishNow($inline))->toThrow(LiveEditConflictException::class, 'Page “Opening hours”')
        ->and(wordsVisitorsSee($page))->toBe(['Their words']);

    DB::table($translation->getTable())->where('translatable_id', currentLivePage($page)->id)->where('workspace_id', 0)->update(['title' => 'Their correction']);

    expect(fn (): mixed => publishNow($inline, $agreedBeforeTheNextChange))->toThrow(LiveEditConflictException::class);

    publishNow($inline, agreedLiveState($inline));

    expect(wordsVisitorsSee($page))->toBe(['Inline words']);
});

it('says so when words edited on their own were edited again after the page was published', function (): void {
    ['page' => $page, 'translation' => $translation] = livePageSaying('First words');
    $inline = inlineEditOf($translation, 'Earlier inline words');
    publishNow(draftOfPageSaying($page, 'First words'));
    $liveNow = Translation::query()->withoutGlobalScopes()->where('translatable_id', currentLivePage($page)->id)->where('workspace_id', 0)->sole();
    (new CopyOnWriteAction)->cloneForEdit($liveNow->fill(['title' => 'Later inline words']), $inline);

    expect(fn (): mixed => publishNow($inline))->toThrow(LiveEditConflictException::class);

    publishNow($inline, agreedLiveState($inline));

    expect(wordsVisitorsSee($page))->toBe(['Later inline words']);
});

it('settles words edited on their own on the page that is live now', function (string $choice, array $words): void {
    ['page' => $page, 'translation' => $translation] = livePageSaying('First words');
    $inline = inlineEditOf($translation, 'Inline words');
    publishNow(draftOfPageSaying($page, 'Their words'));
    $rebaser = new Rebaser;

    $rebaser->resolve($inline, [Translation::class => [$rebaser->analyse($inline)->conflicts()[Translation::class][0] => $choice]]);

    expect($rebaser->analyse($inline)->hasConflicts())->toBeFalse();

    publishNow($inline);

    expect(wordsVisitorsSee($page))->toBe($words);
})->with([
    'keep mine' => ['keep-mine', ['Inline words']],
    'take live' => ['take-live', ['Their words']],
]);

it('publishes the copy of a page whose live address changed meanwhile, but not over the address of another page', function (bool $isOwn): void {
    $site = Site::factory()->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations($site->language)->create();
    $address = PageUrl::query()->withoutGlobalScopes()->where('pageable_id', $page->id)->where('pageable_type', $page->getMorphClass())->firstOrFail();
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $copy = (new CopyOnWriteAction)->cloneForEdit($page->refresh(), $workspace);
    assert($copy instanceof Page);
    AnchorStagedPageContentAction::run($page, $copy, $workspace);
    PageUrl::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->update(['url' => '/new-address']);
    // The page moves to that address on the live site as well, in a row the copy never saw.
    $new = $address->replicate();
    $new->forceFill(['url' => '/new-address', 'shadowed_by_workspace_id' => 0, 'pageable_id' => $isOwn ? $page->id : Page::factory()->site($site)->create()->id])->saveQuietly();

    if (! $isOwn) {
        expect(fn (): Version => (new Publisher)->publish($workspace))->toThrow(UrlCollisionException::class);

        return;
    }

    (new Publisher)->publish($workspace);

    $live = PageUrl::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereNull('deleted_at')->where('url', '/new-address')->sole();
    expect((int) $live->pageable_id)->toBe($copy->id)
        ->and($copy->refresh()->workspace_id)->toBe(0);
})->with(['its own' => true, 'of another page' => false]);

it('keeps a copy that a publish replaced in the bin while the page is live', function (): void {
    ['page' => $page] = livePageSaying('Open daily');
    $workspace = draftOfPageSaying($page, 'Closed on Monday');
    // With the same address Core refuses already.
    PageUrl::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->update(['url' => '/opening-hours']);
    (new Publisher)->publish($workspace);
    $live = currentLivePage($page);
    $replaced = Page::query()->withoutGlobalScopes()->findOrFail($page->id);

    expect($replaced->trashed())->toBeTrue()
        ->and($replaced->restore())->toBeFalse()
        ->and(currentLivePage($page)->id)->toBe($live->id)
        ->and(wordsVisitorsSee($page))->toBe(['Closed on Monday']);

    // Without a live copy it comes back as any page does, and the other one stays then.
    $live->delete();
    expect($replaced->fresh()?->restore())->toBeTrue()
        ->and($live->fresh()?->restore())->toBeFalse()
        ->and(currentLivePage($page)->id)->toBe($page->id);
});

it('takes a page off again when going forward to the release that removed it', function (): void {
    ['page' => $page] = livePageSaying('Open daily');
    $before = (new Publisher)->publish(draftOfPageSaying($page, 'Closed on Monday'));
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $live = currentLivePage($page);
    WorkspaceContext::runWith($workspace, static fn (): ?bool => Page::query()->findOrFail($live->id)->delete());
    $removed = (new Publisher)->publish($workspace);
    $isLive = static fn (): bool => Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->exists();
    expect($isLive())->toBeFalse();

    (new Rollback)->rollbackTo($before);
    expect($isLive())->toBeTrue()->and(wordsVisitorsSee($page))->toBe(['Closed on Monday']);

    (new Rollback)->rollbackTo($removed);
    expect($isLive())->toBeFalse();

    (new Rollback)->rollbackTo($before->refresh());
    expect($isLive())->toBeTrue()->and(wordsVisitorsSee($page))->toBe(['Closed on Monday']);
});
