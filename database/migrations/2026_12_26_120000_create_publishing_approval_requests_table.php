<?php

declare(strict_types=1);

use Capell\Core\Support\Migration\TableShape;
use Capell\Core\Support\TableName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pages and articles somebody sent for review, until they are published or discarded: one request for each.
 *
 * Requests made before this table existed are kept in the page's review history. Those that still wait, or were sent
 * back, are taken over. A page whose changes are reviewed on a copy in a workspace is finished there.
 */
return new class extends Migration
{
    private const string TABLE = 'publishing_approval_requests';

    public function up(): void
    {
        if ($this->wasLeftHalfWay()) {
            $this->takeOverAll();

            return;
        }

        if (TableName::existsAndIsOwned(self::TABLE, basename(__FILE__, '.php'))) {
            return;
        }

        Schema::create(TableName::resolve(self::TABLE), function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained(TableName::resolve('sites'), indexName: TableName::index(self::TABLE, 'site_id', 'foreign'))->cascadeOnDelete();
            $table->string('record_type', 120);
            $table->unsignedBigInteger('record_id');
            // The draft of a live page. Publishing or discarding it ends the request.
            $table->foreignId('page_draft_id')->nullable()->constrained(TableName::resolve('page_drafts'), indexName: TableName::index(self::TABLE, 'page_draft_id', 'foreign'))->cascadeOnDelete();
            $table->foreignUserId('requested_by')->nullable()->constrained('users', indexName: TableName::index(self::TABLE, 'requested_by', 'foreign'))->nullOnDelete();
            $table->dateTime('requested_at');
            $table->foreignUserId('sent_back_by')->nullable()->constrained('users', indexName: TableName::index(self::TABLE, 'sent_back_by', 'foreign'))->nullOnDelete();
            $table->dateTime('sent_back_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['record_type', 'record_id'], TableName::index(self::TABLE, 'record', 'unique'));
        });

        $this->takeOverAll();
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve(self::TABLE));
    }

    /**
     * MySQL keeps a table that was made before the update stopped, without a record of this migration. An empty one may
     * lack its keys, so it is made again. One with requests was finished, and only the rest has to be taken over.
     */
    private function wasLeftHalfWay(): bool
    {
        $table = TableName::resolve(self::TABLE);
        $migration = basename(__FILE__, '.php');

        if (! Schema::hasTable($table) || TableName::migrationRecorded($migration) || ! TableShape::matches(self::TABLE, $migration)) {
            return false;
        }

        if (DB::table($table)->exists()) {
            return true;
        }

        Schema::drop($table);

        return false;
    }

    private function takeOverAll(): void
    {
        $this->takeOver('pages', 'page');
        $this->takeOver('articles', 'article');
    }

    private function takeOver(string $name, string $type): void
    {
        $states = TableName::resolve('page_workflow_states');
        $records = TableName::resolve($name);

        if (! Schema::hasTable($states) || ! Schema::hasTable($records)) {
            return;
        }

        $inWorkspaces = Schema::hasColumn($records, 'workspace_id');

        foreach (DB::table($states)->whereIn('status', ['in_review', 'changes_requested'])->orderBy('id')->get()->chunk(200) as $chunk) {
            $byUuid = $chunk->keyBy('page_uuid');
            $rows = DB::table($records)->whereIn('uuid', $byUuid->keys()->all())->whereNull('deleted_at')->get();
            $onCopies = $inWorkspaces ? $rows->where('workspace_id', '>', 0)->pluck('uuid')->all() : [];

            foreach ($rows as $record) {
                $state = $byUuid->get($record->uuid);
                $isLive = CarbonImmutable::parse($record->visible_from ?? 'now')->lessThanOrEqualTo(CarbonImmutable::now()->addYears(50))
                    && ($record->visible_until === null || CarbonImmutable::parse($record->visible_until)->isFuture());

                if ($state === null || $isLive || ($inWorkspaces && (int) $record->workspace_id > 0) || in_array($record->uuid, $onCopies, true)) {
                    continue;
                }

                $wasSentBack = $state->status === 'changes_requested';

                DB::table(TableName::resolve(self::TABLE))->insertOrIgnore([
                    'site_id' => $record->site_id,
                    'record_type' => $type,
                    'record_id' => $record->id,
                    'requested_by' => $this->sender((string) $record->uuid),
                    'requested_at' => $state->submitted_at ?? $state->updated_at ?? now(),
                    'sent_back_at' => $wasSentBack ? ($state->updated_at ?? now()) : null,
                    'note' => $wasSentBack ? $state->requested_changes_note : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function sender(string $uuid): int|string|null
    {
        $events = TableName::external('stored_events');
        $users = 'users';

        if (! Schema::hasTable($events) || ! Schema::hasTable($users)) {
            return null;
        }

        $meta = DB::table($events)
            ->where('aggregate_uuid', $uuid)
            ->where('event_class', 'like', '%PageSubmittedForReview%')
            ->orderByDesc('aggregate_version')
            ->value('meta_data');
        $sender = data_get(is_string($meta) ? json_decode($meta, true) : null, 'actor_id');

        return (is_int($sender) || is_string($sender)) && DB::table($users)->where('id', $sender)->exists() ? $sender : null;
    }
};
