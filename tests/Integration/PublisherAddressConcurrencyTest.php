<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\UrlCollisionException;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Another page gets the address of a draft while that draft goes live. It needs a second connection whose page is
 * committed, which SQLite with its one writer cannot have; run it with DB_CONNECTION=mysql.
 */
beforeEach(function (): void {
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Needs two MySQL or MariaDB connections; run with DB_CONNECTION=mysql.');
    }

    if (collect(DB::select("show variables like 'innodb_snapshot_isolation'"))->contains('Value', 'ON')) {
        $this->markTestSkipped('This MariaDB ends a release that began before the other page was saved, so the release never gets to look.');
    }

    config()->set('database.connections.other_page', config('database.connections.' . DB::getDefaultConnection()));
    WorkspaceRegistry::reset();
});

afterEach(function (): void {
    WorkspaceRegistry::reset();

    if (config('database.connections.other_page') === null) {
        return;
    }

    DB::purge('other_page');
    // What the other connection committed must not reach the next test.
    RefreshDatabaseState::$migrated = false;
});

it('does not publish a draft at an address that another page got since the release began', function (): void {
    $address = [
        'site_id' => Site::factory()->create()->id,
        'language_id' => Language::factory()->create()->id,
        'url' => '/about',
        'pageable_type' => 'page',
        'created_at' => now(),
        'updated_at' => now(),
    ];
    $workspace = Workspace::factory()->approved()->create();
    DB::table('page_urls')->insert([...$address, 'workspace_id' => $workspace->id, 'pageable_id' => 2]);

    // The release runs in this transaction. From its first read on, it sees the addresses as they were at that moment.
    expect(DB::table('page_urls')->where('workspace_id', 0)->where('url', '/about')->exists())->toBeFalse();
    // Without foreign keys, because the site of this test is not committed.
    Schema::connection('other_page')->withoutForeignKeyConstraints(
        static fn (): bool => DB::connection('other_page')->table('page_urls')->insert([...$address, 'workspace_id' => 0, 'pageable_id' => 1]),
    );

    expect(fn (): Version => (new Publisher)->publish($workspace))->toThrow(UrlCollisionException::class)
        ->and($workspace->fresh()?->status)->toBe(WorkspaceStatusEnum::Approved);
});
