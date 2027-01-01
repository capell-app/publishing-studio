<?php

declare(strict_types=1);

use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\CloneWorkspaceAction;
use Capell\PublishingStudio\Exceptions\RecordInUseException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Rollback\EntityRollbackAction;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Pages of every site share one tree. Whoever changes a place in it waits for their turn before they
 * touch a page: a turn asked for later could wait for somebody who waits for that page.
 */
beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
});

function draftOfPage(Page $page): Workspace
{
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    (new CopyOnWriteAction)->cloneForEdit(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole(), $workspace);

    return $workspace;
}

/** Whether the change asked for its turn before it locked or wrote to any page. */
function waitsItsTurnFirst(Closure $change): bool
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $change();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    $turn = array_find_key($queries, static fn (string $query): bool => str_contains($query, 'site_domain_claim_locks'));
    $write = array_find_key($queries, static fn (string $query): bool => preg_match('/^(update|insert into|delete from) .?pages\b|^select .id. from .pages. where .uuid. in/', $query) === 1);

    return $turn !== null && $write !== null && $turn < $write;
}

it('waits for its turn before a draft, a publish or a rollback changes a page', function (): void {
    $parent = Page::factory()->createOne();
    $page = Page::factory()->parent($parent)->createOne();
    $first = (new Publisher)->publish(draftOfPage($page), bypassWindow: true, bypassChecks: true);

    expect(waitsItsTurnFirst(static fn (): Workspace => draftOfPage($page)))->toBeTrue();

    $workspace = Workspace::query()->latest('id')->firstOrFail();
    $second = null;
    expect(waitsItsTurnFirst(static function () use ($workspace, &$second): void {
        $second = (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
    }))->toBeTrue()
        ->and(waitsItsTurnFirst(static fn (): mixed => EntityRollbackAction::run(Page::class, $page->uuid, $first->refresh())))->toBeTrue()
        ->and(waitsItsTurnFirst(static fn (): mixed => (new Rollback)->rollbackTo($first->refresh())))->toBeTrue()
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue();
});

it('waits for its turn before a page is deleted, copied or moved in a draft', function (): void {
    $page = Page::factory()->createOne();
    $parent = Page::factory()->createOne(['site_id' => $page->site_id]);
    $deletes = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $live = Page::factory()->createOne(['site_id' => $page->site_id]);

    expect(waitsItsTurnFirst(static fn (): mixed => (new CopyOnWriteAction)->cloneForDelete($live->refresh(), $deletes)))->toBeTrue();

    $workspace = draftOfPage($page);
    expect(waitsItsTurnFirst(static fn (): mixed => (new CloneWorkspaceAction)->clone($workspace)))->toBeTrue();

    $draft = Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->sole();
    expect(waitsItsTurnFirst(static fn (): mixed => SaveRecordDraftAction::run($draft, ['parent_id' => $parent->id], User::factory()->createOne(), $workspace)))->toBeTrue()
        ->and($draft->refresh()->parent_id)->toBe($parent->id);
});

it('never places a page beneath a page of another site when it publishes', function (): void {
    $page = Page::factory()->createOne();
    $elsewhere = Page::factory()->createOne();
    $astray = Page::factory()->createOne();
    DB::table('pages')->where('id', $astray->id)->update(['parent_id' => $elsewhere->id]);

    (new Publisher)->publish(draftOfPage($page), bypassWindow: true, bypassChecks: true);

    expect(CheckPageTreeAction::run()->isSound())->toBeTrue()
        ->and(DB::table('pages')->where('id', $astray->id)->value('depth'))->toBe(0);
});

it('never starts a draft under the parent the page had before', function (bool $savedLater): void {
    $parent = Page::factory()->createOne();
    $page = Page::factory()->createOne(['site_id' => $parent->site_id]);
    $opened = Page::query()->whereKey($page->id)->sole();
    $page->parent_id = $parent->id;
    $page->save();
    DB::table('pages')->where('id', $page->id)->update(['updated_at' => $opened->updated_at?->addSeconds($savedLater ? 5 : 0)]);
    $start = static fn (): Model => (new CopyOnWriteAction)->cloneForEdit($opened, Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]));

    if ($savedLater) {
        // Saved after it was opened: the person is told, and nothing is made from the old copy.
        expect($start)->toThrow(RecordInUseException::class);
    } else {
        // The saved time cannot tell the two apart, so the draft takes over the new parent.
        expect(DB::table('pages')->where('id', $start()->getKey())->value('parent_id'))->toBe($parent->id);
    }

    expect(CheckPageTreeAction::run()->isSound())->toBeTrue();
})->with(['moved in the same second' => false, 'moved later' => true]);

it('never files a draft inside a page of another site', function (): void {
    $page = Page::factory()->createOne();
    $elsewhere = Page::factory()->createOne();
    DB::table('pages')->where('id', $page->id)->update(['parent_id' => $elsewhere->id]);
    $before = DB::table('pages')->where('id', $elsewhere->id)->value('_rgt');

    draftOfPage($page);

    expect(DB::table('pages')->where('id', $elsewhere->id)->value('_rgt'))->toBe($before);
});

it('keeps the main page that an editor chose for a page when a draft of it goes live', function (): void {
    $main = Page::factory()->createOne();
    $chosen = ['canonical_page_id' => $main->id, 'canonical_pageable_type' => $main->getMorphClass(), 'canonical_pageable_id' => $main->id];
    $copy = Page::factory()->createOne(['site_id' => $main->site_id, 'meta' => $chosen]);

    (new Publisher)->publish(draftOfPage($main), bypassWindow: true, bypassChecks: true);

    $live = Page::query()->where('uuid', $main->uuid)->sole()->getKey();

    expect($live)->not->toBe($main->id)
        ->and($copy->refresh()->meta['canonical_page_id'])->toBe($live)
        ->and($copy->meta['canonical_pageable_id'])->toBe($live);
});
