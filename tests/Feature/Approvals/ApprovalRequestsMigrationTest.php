<?php

declare(strict_types=1);

use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Exceptions\ForeignTableException;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Making a table ends the transaction of a test on MySQL, so this has a database of its own.
uses(UsesIsolatedMigrationDatabase::class);

/** The steps of the update that makes the table, on an install without it. */
function approvalRequestsMigration(string ...$steps): void
{
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_26_120000_create_publishing_approval_requests_table.php';
    assert(is_object($migration));

    foreach ($steps as $step) {
        assert(method_exists($migration, $step));
        $migration->{$step}();
    }
}

function requestBeforeTheUpdate(Page $page, PageWorkflowStatus $status, ?string $note = null): void
{
    PageWorkflowState::query()->create(['page_uuid' => $page->uuid, 'status' => $status, 'submitted_at' => now()->subDays(2), 'requested_changes_note' => $note]);
}

it('takes over the requests that wait, with who sent them, and the notes of those that went back', function (): void {
    $author = User::factory()->createOne();
    $draft = ['visible_from' => now()->addYears(100), 'visible_until' => null];
    $waiting = Page::factory()->create($draft);
    $back = Page::factory()->create($draft);
    $live = Page::factory()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
    $done = Page::factory()->create($draft);
    requestBeforeTheUpdate($waiting, PageWorkflowStatus::InReview);
    requestBeforeTheUpdate($back, PageWorkflowStatus::ChangesRequested, 'Shorter, please.');
    requestBeforeTheUpdate($live, PageWorkflowStatus::InReview);
    requestBeforeTheUpdate($done, PageWorkflowStatus::Approved);
    DB::table('stored_events')->insert([
        'aggregate_uuid' => $waiting->uuid, 'aggregate_version' => 900, 'event_version' => 1, 'event_class' => 'Capell\\Core\\EventSourcing\\Events\\PageSubmittedForReview',
        'event_properties' => '{}', 'meta_data' => json_encode(['actor_id' => $author->getKey()]), 'created_at' => now(),
    ]);

    // Run twice, as after an update that stopped half-way.
    approvalRequestsMigration('down', 'up', 'up');

    expect(ApprovalRequest::query()->pluck('record_id')->all())->toEqualCanonicalizing([$waiting->id, $back->id])
        ->and(ApprovalRequest::of($waiting)?->isFrom($author))->toBeTrue()
        ->and(ApprovalRequest::of($waiting)?->isOpenFor($waiting))->toBeTrue()
        ->and(ApprovalRequest::of($waiting)?->wasSentBack())->toBeFalse()
        ->and(ApprovalRequest::of($back)?->wasSentBack())->toBeTrue()
        ->and(ApprovalRequest::of($back)?->note)->toBe('Shorter, please.');

    approvalRequestsMigration('down');
    expect(Schema::hasTable(TableName::resolve('publishing_approval_requests')))->toBeFalse();
});

it('takes over what waits when the update stopped after the table was made', function (bool $hadBegun): void {
    $draft = ['visible_from' => now()->addYears(100), 'visible_until' => null];
    [$first, $second] = [Page::factory()->create($draft), Page::factory()->create($draft)];
    requestBeforeTheUpdate($first, PageWorkflowStatus::InReview);
    approvalRequestsMigration('down', 'up');

    if (! $hadBegun) {
        ApprovalRequest::query()->delete();
    }

    requestBeforeTheUpdate($second, PageWorkflowStatus::InReview);
    DB::table('migrations')->where('migration', 'like', '%create_publishing_approval_requests_table')->delete();

    approvalRequestsMigration('up', 'up');

    expect(ApprovalRequest::query()->pluck('record_id')->all())->toEqualCanonicalizing([$first->id, $second->id]);
})->with(['with nothing in it' => false, 'with some requests in it' => true]);

it('leaves a table of the same name that another application made', function (): void {
    approvalRequestsMigration('down');
    Schema::create(TableName::resolve('publishing_approval_requests'), static function (Blueprint $table): void {
        $table->id();
        $table->string('subject');
    });
    DB::table('migrations')->where('migration', 'like', '%create_publishing_approval_requests_table')->delete();

    expect(fn () => approvalRequestsMigration('up'))->toThrow(ForeignTableException::class)
        ->and(Schema::hasColumn(TableName::resolve('publishing_approval_requests'), 'subject'))->toBeTrue();
});
