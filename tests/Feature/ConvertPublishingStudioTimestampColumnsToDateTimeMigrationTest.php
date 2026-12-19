<?php

declare(strict_types=1);

use Capell\Tests\Support\RequestedServerDatabase;
use Capell\Tests\Support\TimestampColumnScenario;

function runPublishingStudioTimestampToDateTimeMigration(): void
{
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_12_000001_convert_publishing_studio_timestamp_columns_to_datetime.php';
    $migration->up();
}

afterEach(function (): void {
    RequestedServerDatabase::restore(static fn () => TimestampColumnScenario::drop('publishing_scheduler_events'));
});

it('converts the TIMESTAMP column an existing install holds to DATETIME, keeping its value and index, once', function (): void {
    RequestedServerDatabase::use();
    $table = TimestampColumnScenario::create('publishing_scheduler_events', 'scheduled_for', 'timestamp');

    runPublishingStudioTimestampToDateTimeMigration();
    $converted = TimestampColumnScenario::column($table, 'scheduled_for');
    $again = TimestampColumnScenario::alterStatements(runPublishingStudioTimestampToDateTimeMigration(...));

    expect($converted['type'])->toBe('datetime')
        ->and($converted['indexed'])->toBeTrue()
        ->and($converted['value'])->toBe(TimestampColumnScenario::VALUE)
        ->and($again)->toBe([]);
});

it('changes nothing on a fresh install, where the column is already DATETIME', function (): void {
    RequestedServerDatabase::use();
    $table = TimestampColumnScenario::create('publishing_scheduler_events', 'scheduled_for', 'datetime');

    $statements = TimestampColumnScenario::alterStatements(runPublishingStudioTimestampToDateTimeMigration(...));

    expect($statements)->toBe([])
        ->and(TimestampColumnScenario::column($table, 'scheduled_for'))->toBe(['type' => 'datetime', 'indexed' => true, 'value' => TimestampColumnScenario::VALUE]);
});
