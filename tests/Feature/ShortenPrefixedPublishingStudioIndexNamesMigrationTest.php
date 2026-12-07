<?php

declare(strict_types=1);

use Capell\Tests\Support\PrefixedIndexRenameScenario;
use Capell\Tests\Support\RequestedServerDatabase;
use Illuminate\Support\Facades\DB;

/** @return list<array{string, list<string>, string}> base table, columns, index type of each long name under capell_ */
function publishingStudioLongIndexNames(): array
{
    return [
        ['workspace_review_assignments', ['reviewer_type', 'reviewer_id'], 'index'],
        ['publishing_revisions', ['revisionable_type', 'revisionable_id'], 'index'],
        ['publishing_scheduler_events', ['event_type', 'state', 'scheduled_for'], 'index'],
        ['publishing_scheduler_events', ['site_id', 'state', 'scheduled_for'], 'index'],
        ['publishing_scheduler_deliveries', ['scheduler_event_id'], 'foreign'],
        ['publishing_scheduler_deliveries', ['scheduler_event_id', 'state'], 'index'],
        ['publishing_scheduler_ical_tokens', ['owner_type', 'owner_id'], 'index'],
    ];
}

function runPublishingStudioShortenIndexNamesMigration(): void
{
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_06_000001_shorten_prefixed_publishing_studio_index_names.php';
    $migration->up();
}

afterEach(function (): void {
    RequestedServerDatabase::restore(static fn () => PrefixedIndexRenameScenario::drop(publishingStudioLongIndexNames()));
});

it('renames the long publishing studio index names a prefixed install holds to the names a fresh install gets, once', function (bool $truncated): void {
    $driver = RequestedServerDatabase::use();
    $expected = PrefixedIndexRenameScenario::create(publishingStudioLongIndexNames(), $truncated);

    // Every name fits once truncated to 63; whole names over 64 cannot exist on MySQL or MariaDB. SQLite keeps no
    // foreign-key names, so a package whose long names are all foreign keys is proven on the other databases.
    expect($truncated && ($driver !== 'sqlite' || array_diff(array_column(publishingStudioLongIndexNames(), 2), ['foreign']) !== []) ? array_merge(...array_values($expected['indexes']), ...array_values($expected['foreign'])) : [true])->not->toBeEmpty();

    runPublishingStudioShortenIndexNamesMigration();
    $renamed = PrefixedIndexRenameScenario::names(publishingStudioLongIndexNames());
    runPublishingStudioShortenIndexNamesMigration();

    expect($driver)->toBe(in_array(getenv('DB_CONNECTION'), ['mysql', 'mariadb'], true) ? getenv('DB_CONNECTION') : 'sqlite')
        ->and($renamed)->toBe($expected)
        ->and(PrefixedIndexRenameScenario::names(publishingStudioLongIndexNames()))->toBe($renamed);
})->with([
    'whole names, as SQLite keeps them and MySQL keeps those of 64 characters' => false,
    'names PostgreSQL truncated to 63 characters' => true,
]);

it('changes no schema on an install without a table prefix', function (): void {
    config(['capell.database.table_prefix' => '']);
    DB::enableQueryLog();

    runPublishingStudioShortenIndexNamesMigration();

    expect(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => preg_match('/^\s*(alter|create|drop)\b/i', $query) === 1))->toBe([]);
});
