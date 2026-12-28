<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\Approvals\SendForReviewAction;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Two people send something for review at the same moment. This needs a second connection, and so MySQL or PostgreSQL:
 * DB_CONNECTION=mysql DB_HOST=... --configuration=phpunit.mariadb.xml. SQLite has one connection and no row locks.
 */
uses(CreatesAdminUser::class, UsesIsolatedMigrationDatabase::class);

afterEach(function (): void {
    DB::purge('someone_else');
});

it('lets somebody send one page while another is being sent', function (): void {
    if (DB::getDriverName() === 'sqlite') {
        $this->markTestSkipped('Two connections with row locks need MySQL.');
    }

    $this->actingAsAdmin();
    $sender = auth()->user();
    throw_unless($sender instanceof Authenticatable, RuntimeException::class);
    $page = Page::factory()->createOne(['visible_from' => now()->addYears(100)]);
    $other = Page::factory()->createOne(['visible_from' => now()->addYears(100), 'site_id' => $page->site_id]);
    $this->setApprovals($page->site, true);
    config()->set('database.connections.someone_else', DB::connection()->getConfig());
    $someoneElse = DB::connection('someone_else');
    $someoneElse->statement(DB::getDriverName() === 'pgsql' ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');

    $outcome = DB::transaction(static function () use ($page, $other, $someoneElse, $sender): string {
        SendForReviewAction::run($page, $sender);

        try {
            $someoneElse->table((new ApprovalRequest)->getTable())->insert([
                'site_id' => $other->site_id, 'record_type' => $other->getMorphClass(), 'record_id' => $other->id, 'requested_at' => now(),
            ]);
        } catch (QueryException) {
            return 'waited';
        }

        return 'sent';
    });

    // Both waiting for each other ends one of them with an error.
    expect($outcome)->toBe('sent')
        ->and(ApprovalRequest::query()->count())->toBe(2);

    // The same page twice stays one request.
    SendForReviewAction::run($page, $sender);
    expect(ApprovalRequest::query()->count())->toBe(2);
});
