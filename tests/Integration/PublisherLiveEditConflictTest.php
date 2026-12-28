<?php

declare(strict_types=1);

use Capell\PublishingStudio\Actions\BuildPublishReadinessAction;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\CloneOptions;
use Capell\PublishingStudio\CloneWorkspaceAction;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rebaser;
use Capell\PublishingStudio\Tests\Integration\Fixtures\ShadowableDraftableFixture;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Schema::create('shadowable_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
        $table->uuid('uuid');
        $table->string('name');
        $table->unsignedInteger('views_count')->default(0);
        $table->timestamps();
        $table->softDeletes();
    });

    WorkspaceContext::clear();
    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(ShadowableDraftableFixture::class);
});

afterEach(function (): void {
    Schema::dropIfExists('shadowable_draftable_fixtures');
    WorkspaceContext::clear();
    WorkspaceRegistry::reset();
});

function liveEditConflictFixture(string $name = 'Live title'): ShadowableDraftableFixture
{
    return ShadowableDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => 0,
        'shadowed_by_workspace_id' => 0,
        'uuid' => (string) Str::uuid(),
        'name' => $name,
    ]);
}

function forkIntoWorkspace(ShadowableDraftableFixture $live, Workspace $workspace, string $draftName): void
{
    $live->name = $draftName;
    (new CopyOnWriteAction)->cloneForEdit($live, $workspace);
}

function editLiveDirectly(ShadowableDraftableFixture $live, string $name): void
{
    WorkspaceContext::clear();

    $fresh = ShadowableDraftableFixture::query()->withoutGlobalScopes()->findOrFail($live->id);
    $fresh->name = $name;
    $fresh->save();
}

function liveName(string $uuid): ?string
{
    $name = DB::table('shadowable_draftable_fixtures')
        ->where('workspace_id', 0)
        ->where('uuid', $uuid)
        ->whereNull('deleted_at')
        ->value('name');

    return is_string($name) ? $name : null;
}

it('refuses to publish a workspace over a live row edited directly after the fork', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $live = liveEditConflictFixture();

    forkIntoWorkspace($live, $workspace, 'Workspace title');
    editLiveDirectly($live, 'Edited directly on live');

    expect(fn (): mixed => (new Publisher)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true))
        ->toThrow(LiveEditConflictException::class);

    expect(liveName($live->uuid))->toBe('Edited directly on live');
});

it('reports the live edit as a conflict even when no other workspace has published', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $live = liveEditConflictFixture();

    forkIntoWorkspace($live, $workspace, 'Workspace title');
    editLiveDirectly($live, 'Edited directly on live');

    // Touching the workspace after the live edit used to hide the conflict.
    $workspace->refresh()->touch();

    $report = (new Rebaser)->analyse($workspace->refresh());
    $dryRun = (new Publisher)->dryRun($workspace, bypassWindow: true);

    expect($report->conflicts())->toBe([ShadowableDraftableFixture::class => [$live->uuid]])
        ->and($dryRun->hasConflicts())->toBeTrue()
        ->and($dryRun->wouldPublish)->toBeFalse()
        ->and($dryRun->failure)->toBeInstanceOf(LiveEditConflictException::class);
});

it('publishes once the editor keeps their workspace version of a conflicting row', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $live = liveEditConflictFixture();

    forkIntoWorkspace($live, $workspace, 'Workspace title');
    editLiveDirectly($live, 'Edited directly on live');

    $rebaser = new Rebaser;
    $rebaser->resolve($workspace, [ShadowableDraftableFixture::class => [$live->uuid => 'keep-mine']]);

    expect($rebaser->analyse($workspace->refresh())->hasConflicts())->toBeFalse();

    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

    expect(liveName($live->uuid))->toBe('Workspace title');
});

it('publishes untouched forks and ignores counter churn on the live row', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $live = liveEditConflictFixture();

    forkIntoWorkspace($live, $workspace, 'Workspace title');

    DB::table('shadowable_draftable_fixtures')
        ->where('id', $live->id)
        ->update(['views_count' => 42, 'updated_at' => now()->addHour()]);

    (new Publisher)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true);

    expect(liveName($live->uuid))->toBe('Workspace title');
});

it('carries fork revisions into a cloned workspace', function (): void {
    $source = Workspace::factory()->approved()->create();
    $live = liveEditConflictFixture();

    forkIntoWorkspace($live, $source, 'Workspace title');

    $clone = (new CloneWorkspaceAction)->clone($source, new CloneOptions(copyDrafts: true));
    editLiveDirectly($live, 'Edited directly on live');

    expect((new Rebaser)->analyse($clone)->conflicts())
        ->toBe([ShadowableDraftableFixture::class => [$live->uuid]]);
});

it('records a fork baseline when a draft is saved through the record draft action', function (): void {
    $this->actingAsUser();
    $workspace = Workspace::factory()->approved()->create();
    $live = liveEditConflictFixture();
    $live->forceFill(['updated_at' => now()->addYear()])->saveQuietly();

    SaveRecordDraftAction::run($live, ['name' => 'Workspace title'], $this->authenticatedUser(), $workspace);

    // The live row's updated_at lies after the fork time, so only a recorded
    // baseline can tell this untouched row apart from a live edit.
    expect(DB::table('workspace_fork_revisions')->where('workspace_id', $workspace->id)->where('draftable_uuid', $live->uuid)->count())->toBe(1)
        ->and((new Rebaser)->analyse($workspace->refresh())->hasConflicts())->toBeFalse();

    editLiveDirectly($live, 'Edited directly on live');

    expect((new Rebaser)->analyse($workspace->refresh())->conflicts())
        ->toBe([ShadowableDraftableFixture::class => [$live->uuid]]);
});

it('still detects live edits for workspaces forked before fork revisions were recorded', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $live = liveEditConflictFixture();

    forkIntoWorkspace($live, $workspace, 'Workspace title');

    // A workspace forked before this release has no recorded fork revision.
    DB::table('workspace_fork_revisions')->where('workspace_id', $workspace->id)->delete();

    DB::table('shadowable_draftable_fixtures')
        ->where('id', $live->id)
        ->update(['name' => 'Edited directly on live', 'updated_at' => now()->addMinute()]);

    expect(fn (): mixed => (new Publisher)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true))
        ->toThrow(LiveEditConflictException::class);
});

it('keeps the live row when the editor takes live for a soft-deletable conflict', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $live = liveEditConflictFixture();

    forkIntoWorkspace($live, $workspace, 'Workspace title');
    editLiveDirectly($live, 'Edited directly on live');

    $rebaser = new Rebaser;
    $rebaser->resolve($workspace, [ShadowableDraftableFixture::class => [$live->uuid => 'take-live']]);

    expect($rebaser->analyse($workspace->refresh())->hasConflicts())->toBeFalse()
        ->and(DB::table('shadowable_draftable_fixtures')->where('id', $live->id)->value('shadowed_by_workspace_id'))->toBe(0);

    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

    expect(liveName($live->uuid))->toBe('Edited directly on live');
});

it('tells the editor which live edits block publishing', function (): void {
    $workspace = Workspace::factory()->approved()->create();
    $live = liveEditConflictFixture();

    forkIntoWorkspace($live, $workspace, 'Workspace title');
    editLiveDirectly($live, 'Edited directly on live');

    $readiness = BuildPublishReadinessAction::run($workspace->refresh(), canBypassReleaseWindow: true);

    expect($readiness->wouldPublish)->toBeFalse()
        ->and($readiness->conflictCount)->toBe(1)
        ->and($readiness->failureMessage)->toBeNull()
        ->and($readiness->blockingIssues)->toContain(__('capell-publishing-studio::workspace.release.blocking.live_edit_conflicts', ['count' => 1]));
});
