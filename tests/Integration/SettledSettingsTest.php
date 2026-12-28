<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Contracts\SettlesSettingsBetweenCopies;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
});

/** A package that keeps a note from every copy. */
function settleNotes(): void
{
    app()->bind('test.settles-notes', static fn (): SettlesSettingsBetweenCopies => new class implements SettlesSettingsBetweenCopies
    {
        public function settingsKey(): string
        {
            return 'notes';
        }

        public function settle(Model $incoming, Model $outgoing, bool $isRestore): mixed
        {
            return [
                ...(array) data_get($incoming->getAttribute('meta'), 'notes'),
                ...(array) data_get($outgoing->getAttribute('meta'), 'notes'),
                ...($isRestore ? ['restored'] : []),
            ];
        }
    });
    app()->tag(['test.settles-notes'], SettlesSettingsBetweenCopies::TAG);
}

function draftWithNote(Page $page, string $note): Workspace
{
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    (new CopyOnWriteAction)->cloneForEdit($page->fill(['meta' => ['robots' => ['noarchive'], 'notes' => [$note]]]), $workspace);

    return $workspace;
}

function liveCopyWithNotes(Page $page): Page
{
    return Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
}

it('lets a package settle its own setting when a draft or an earlier release goes live', function (): void {
    settleNotes();
    $page = Page::factory()->create(['meta' => ['robots' => ['noarchive']]]);
    $publisher = new Publisher;
    $first = $publisher->publish(draftWithNote($page->fresh(), 'first'), bypassWindow: true, bypassChecks: true);

    $draft = draftWithNote(liveCopyWithNotes($page), 'second');
    $live = liveCopyWithNotes($page);
    $live->update(['meta' => [...$live->meta ?? [], 'notes' => ['live']]]);

    $publisher->publish($draft, bypassWindow: true, bypassChecks: true);
    expect(liveCopyWithNotes($page)->meta)->toEqual(['robots' => ['noarchive'], 'notes' => ['second', 'live']]);

    (new Rollback)->rollbackTo($first->refresh());
    expect(data_get(liveCopyWithNotes($page)->meta, 'notes'))->toBe(['live', 'second', 'live', 'restored']);
});

it('still asks before replacing any other setting changed on the live page', function (): void {
    settleNotes();
    $page = Page::factory()->create(['meta' => ['robots' => []]]);
    $draft = draftWithNote($page->fresh(), 'draft');
    $page->fresh()->update(['meta' => ['robots' => ['noindex']]]);

    expect(fn (): Version => (new Publisher)->publish($draft, bypassWindow: true, bypassChecks: true))->toThrow(LiveEditConflictException::class);
});

it('accepts what an earlier version recorded about a live page nobody has changed', function (): void {
    $page = Page::factory()->create(['meta' => ['robots' => ['noarchive'], 'notes' => ['before']]]);
    $draft = draftWithNote($page->fresh(), 'draft');
    // Recorded while no package settled the setting, so the setting is part of it.
    $recorded = DB::table('workspace_fork_revisions')->where('workspace_id', $draft->id)->value('fingerprint');
    settleNotes();

    $row = (array) DB::table('pages')->find($page->id);
    expect(new WorkspaceForkRevisions()->fingerprint($row))->not->toBe($recorded);

    (new Publisher)->publish($draft, bypassWindow: true, bypassChecks: true);

    expect(data_get(liveCopyWithNotes($page)->meta, 'notes'))->toBe(['draft', 'before']);
});
