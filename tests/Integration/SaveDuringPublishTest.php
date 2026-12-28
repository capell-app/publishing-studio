<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Exceptions\RecordInUseException;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rebaser;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Rollback\EntityRollbackAction;
use Capell\PublishingStudio\Rollback\EntityRollbackReport;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Somebody saves a live record while a release is being published. The tests with a second connection need MySQL, where the
 * data is committed for both to see: DB_CONNECTION=mysql DB_HOST=... --configuration=phpunit.mariadb.xml. SQLite has one
 * connection and no row locks, so there the reads are checked for asking for one.
 */
uses(UsesIsolatedMigrationDatabase::class);

function layoutDraftNamed(Layout $layout, string $name): Workspace
{
    $workspace = Workspace::factory()->create();
    WorkspaceContext::runWith($workspace, static fn (): bool => $layout->refresh()->update(['name' => $name]));

    return $workspace;
}

function publishWorkspace(Workspace $workspace, ?string $agreedTo = null): Version
{
    $workspace->refresh()->update(['status' => WorkspaceStatusEnum::Approved]);

    return resolve(Publisher::class)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true, replaceLiveState: $agreedTo);
}

/**
 * Saves a name through a second connection right after the publish ran the first query that matches.
 *
 * @return Closure(): string what became of the save: "saved", "waited" for the publish, or "never tried"
 */
function savesMeanwhile(string $after, string $table, int $id, string $name): Closure
{
    if (DB::getDriverName() === 'sqlite') {
        test()->markTestSkipped('Two connections with row locks need MySQL.');
    }

    config()->set('database.connections.someone_else', DB::connection()->getConfig());
    DB::connection('someone_else')->statement(DB::getDriverName() === 'pgsql' ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    $outcome = 'never tried';

    DB::listen(static function (QueryExecuted $query) use (&$outcome, $after, $table, $id, $name): void {
        if ($outcome !== 'never tried' || $query->connectionName === 'someone_else' || preg_match($after, $query->sql) !== 1) {
            return;
        }

        $outcome = 'saved';

        try {
            DB::connection('someone_else')->table($table)->where('id', $id)->update(['name' => $name, 'updated_at' => now()->addSecond()]);
        } catch (QueryException $queryException) {
            throw_unless(($queryException->errorInfo[1] ?? null) === 1205 || $queryException->getCode() === '55P03', $queryException);
            $outcome = 'waited';
        }
    });

    return static function () use (&$outcome): string {
        return $outcome;
    };
}

/** @return list<string> the queries, with a mark on each read that asks for a lock */
function queriesOf(Closure $callback): array
{
    $connection = DB::connection();

    if ($connection->getDriverName() !== 'sqlite') {
        test()->markTestSkipped('The tests with a second connection cover this database.');
    }

    $grammar = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return '/* for update */';
        }
    });
    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        $callback();
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    return $queries;
}

/**
 * @param  list<string>  $queries
 * @return list<string> the reads that match, up to the first write to the table that sets the column
 */
function readsBeforeWriting(array $queries, string $table, string $column, string $reads): array
{
    foreach ($queries as $position => $query) {
        if (preg_match('~^update "' . $table . '" set .*"' . $column . '" = ~', $query) === 1) {
            return array_values(array_filter(array_slice($queries, 0, $position), static fn (string $read): bool => preg_match($reads, $read) === 1));
        }
    }

    throw new RuntimeException('Nothing was written to ' . $table . '.');
}

afterEach(function (): void {
    DB::purge('someone_else');
    WorkspaceContext::clear();
});

it('asks before replacing a layout saved just before the publish compared it', function (): void {
    $layout = Layout::factory()->create(['name' => 'Live']);
    $workspace = layoutDraftNamed($layout, 'Draft');
    $outcome = savesMeanwhile('~^select .id. from .layouts. where .*workspace_id. = ~', 'layouts', $layout->id, 'Saved meanwhile');

    expect(static fn (): Version => publishWorkspace($workspace))->toThrow(LiveEditConflictException::class)
        ->and($outcome())->toBe('saved')
        ->and($layout->refresh()->name)->toBe('Saved meanwhile');
});

it('keeps a layout from being saved between comparing it and publishing it', function (): void {
    $layout = Layout::factory()->create(['name' => 'Live']);
    $workspace = layoutDraftNamed($layout, 'Draft');
    // Approved first, so that the next change of its status is the publish.
    $workspace->refresh()->update(['status' => WorkspaceStatusEnum::Approved]);
    $outcome = savesMeanwhile('~^update .workspaces. set .*status. = ~', 'layouts', $layout->id, 'Saved meanwhile');
    publishWorkspace($workspace);

    expect($outcome())->toBe('waited')
        ->and($layout->refresh()->name)->toBe('Draft');
});

it('asks again when a layout is saved after somebody agreed to replace it', function (): void {
    $layout = Layout::factory()->create(['name' => 'Live']);
    $workspace = layoutDraftNamed($layout, 'Draft');
    $layout->refresh()->update(['name' => 'Agreed to replace']);
    $rebaser = new Rebaser;
    $agreedTo = $rebaser->liveState($rebaser->analyse($workspace));
    $outcome = savesMeanwhile('~^select .id. from .layouts. where .*workspace_id. = ~', 'layouts', $layout->id, 'Saved meanwhile');

    expect(static fn (): Version => publishWorkspace($workspace, $agreedTo))->toThrow(LiveEditConflictException::class)
        ->and($outcome())->toBe('saved')
        ->and($layout->refresh()->name)->toBe('Saved meanwhile');
});

it('writes down a layout saved during a roll back before replacing it', function (): void {
    $layout = Layout::factory()->create(['name' => 'Live']);
    $first = publishWorkspace(layoutDraftNamed($layout, 'First'));
    publishWorkspace(layoutDraftNamed($layout, 'Second'));
    $outcome = savesMeanwhile('~^select .id. from .pages. where .workspace_id. = ~', 'layouts', $layout->id, 'Saved meanwhile');
    $rolledBack = resolve(Rollback::class)->rollbackTo($first->refresh());

    $replaced = PublishingRevision::query()->where('version_id', $rolledBack->id)->where('revisionable_type', Layout::class)->where('revisionable_id', $layout->id)->sole();

    expect($outcome())->toBe('saved')
        ->and($layout->refresh()->name)->toBe('First')
        ->and($replaced->before_payload['name'] ?? null)->toBe('Saved meanwhile');
});

it('still warns the draft of a page that was edited while its parent was published', function (): void {
    $parent = Page::factory()->create(['name' => 'Parent']);
    $child = Page::factory()->create(['name' => 'Child', 'parent_id' => $parent->id]);
    $author = User::factory()->create();
    $childDraft = SaveRecordDraftAction::run($child, ['name' => 'Child draft'], $author)->workspace;
    $parentDraft = SaveRecordDraftAction::run($parent->refresh(), ['name' => 'Parent draft'], $author)->workspace;
    $outcome = savesMeanwhile('~^select \* from .pages. where .id. in ~', 'pages', $child->id, 'Saved meanwhile');
    publishWorkspace($parentDraft);

    if ($outcome() === 'waited') {
        DB::table('pages')->where('id', $child->id)->update(['name' => 'Saved meanwhile', 'updated_at' => now()->addSecond()]);
    }

    expect($outcome())->not->toBe('never tried')
        ->and(static fn (): Version => publishWorkspace($childDraft))->toThrow(LiveEditConflictException::class)
        ->and($child->refresh()->name)->toBe('Saved meanwhile');
});

it('locks a live layout before comparing it with a draft and writing over it', function (): void {
    $layout = Layout::factory()->create(['name' => 'Live']);
    $workspace = layoutDraftNamed($layout, 'Draft');
    $layout->refresh()->update(['name' => 'Agreed to replace']);
    $rebaser = new Rebaser;
    $agreedTo = $rebaser->liveState($rebaser->analyse($workspace));
    $reads = readsBeforeWriting(queriesOf(static fn (): Version => publishWorkspace($workspace, $agreedTo)), 'layouts', 'name', '~^select .* from "layouts" where .*"id" = ~');

    expect($reads)->not->toBeEmpty()->each->toContain('/* for update */');
});

it('locks a live layout before a roll back writes over it', function (): void {
    $layout = Layout::factory()->create(['name' => 'Live']);
    $first = publishWorkspace(layoutDraftNamed($layout, 'First'));
    publishWorkspace(layoutDraftNamed($layout, 'Second'));
    $reads = readsBeforeWriting(queriesOf(static fn (): Version => resolve(Rollback::class)->rollbackTo($first->refresh())), 'layouts', 'name', '~^select .* from "layouts" where .*"id" = ~');

    expect($reads)->not->toBeEmpty()->and(end($reads))->toContain('/* for update */');
});

it('locks the pages whose parent it moves', function (): void {
    $parent = Page::factory()->create(['name' => 'Parent']);
    Page::factory()->create(['name' => 'Child', 'parent_id' => $parent->id]);
    $workspace = SaveRecordDraftAction::run($parent->refresh(), ['name' => 'Parent draft'], User::factory()->create())->workspace;
    $reads = readsBeforeWriting(queriesOf(static fn (): Version => publishWorkspace($workspace)), 'pages', 'parent_id', '~^select \* from "pages" where "id" in ~');

    expect($reads)->not->toBeEmpty()->and(end($reads))->toContain('/* for update */');
});

it('locks every copy of a page before it changes which one is live, or a draft of it', function (string $action): void {
    // The items on a page are saved under the same lock.
    $page = Page::factory()->create(['name' => 'Live']);
    $start = static fn (string $name): Workspace => SaveRecordDraftAction::run(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole(), ['name' => $name], User::factory()->create())->workspace;
    $first = publishWorkspace($start('First'));
    $workspace = $start('Second');
    $act = match ($action) {
        'start' => static fn (): Workspace => $start('Third'),
        'publish' => static fn (): Version => publishWorkspace($workspace),
        'roll back only this page' => static fn (): EntityRollbackReport => EntityRollbackAction::run(Page::class, (string) $page->uuid, $first->refresh()),
        'take the live version' => static function () use ($workspace, $page): void {
            resolve(Rebaser::class)->resolve($workspace, [Page::class => [(string) $page->uuid => 'take-live']]);
        },
        default => static fn (): Version => resolve(Rollback::class)->rollbackTo($first->refresh()),
    };

    if (str_starts_with($action, 'roll back')) {
        publishWorkspace($workspace);
    }

    $queries = queriesOf($act);
    $locked = array_find_key($queries, static fn (string $query): bool => str_starts_with($query, 'select "id" from "pages" where "uuid" in') && str_contains($query, '/* for update */'));
    $written = array_find_key($queries, static fn (string $query): bool => preg_match('~^(update|insert into|delete from) "pages"~', $query) === 1);

    expect($locked)->toBeInt()->and($written)->toBeGreaterThan((int) $locked);
})->with(['start', 'publish', 'roll back', 'roll back only this page', 'take the live version']);

it('refuses a draft of a page that was replaced after it was opened', function (): void {
    // Bug caught: the draft was started from the copy that a release had just put aside.
    $page = Page::factory()->create(['name' => 'Live']);
    $author = User::factory()->create();
    $opened = Page::query()->whereKey($page->id)->sole();
    publishWorkspace(SaveRecordDraftAction::run($page, ['name' => 'Published meanwhile'], $author)->workspace);
    $workspaces = Workspace::query()->count();

    expect(static fn () => SaveRecordDraftAction::run($opened, ['name' => 'Too late'], $author))->toThrow(RecordInUseException::class, 'changed in another editor')
        ->and(Workspace::query()->count())->toBe($workspaces)
        ->and(Page::query()->where('uuid', $page->uuid)->sole()->name)->toBe('Published meanwhile');
});
