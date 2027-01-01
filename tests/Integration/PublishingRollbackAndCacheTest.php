<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\InvalidatePublishedWorkspaceFrontendCacheAction;
use Capell\PublishingStudio\Actions\RollbackPublishingReleaseAction;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Tests\Integration\Fixtures\ShadowableDraftableFixture;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function createShadowableFixtureTable(): void
{
    Schema::create('shadowable_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
        $table->softDeletes();
    });
}

function publishShadowableFixture(string $name): Version
{
    $workspace = Workspace::factory()->approved()->create();

    ShadowableDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => $workspace->id,
        'uuid' => (string) Str::uuid(),
        'name' => $name,
    ]);

    return (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
}

afterEach(function (): void {
    Schema::dropIfExists('shadowable_draftable_fixtures');
});

describe('version rollback', function (): void {
    beforeEach(function (): void {
        createShadowableFixtureTable();
        WorkspaceRegistry::reset();
        WorkspaceRegistry::register(ShadowableDraftableFixture::class);
    });

    afterEach(fn () => WorkspaceRegistry::reset());

    it('keeps rows created directly on live after the target release', function (): void {
        $target = publishShadowableFixture('released');
        publishShadowableFixture('later release');

        $uploadedOnLive = ShadowableDraftableFixture::query()->withoutGlobalScopes()->create([
            'workspace_id' => 0,
            'uuid' => (string) Str::uuid(),
            'name' => 'saved directly on live',
        ]);

        (new Rollback)->rollbackTo($target);

        expect(DB::table('shadowable_draftable_fixtures')->where('id', $uploadedOnLive->id)->whereNull('deleted_at')->exists())->toBeTrue()
            ->and(DB::table('shadowable_draftable_fixtures')->where('name', 'later release')->whereNull('deleted_at')->exists())->toBeFalse();
    });

    it('names what was saved on live after its release, before a rollback takes it off', function (): void {
        $target = publishShadowableFixture('released');
        publishShadowableFixture('later release');
        publishShadowableFixture('untouched release');
        ShadowableDraftableFixture::query()->withoutGlobalScopes()->create(['workspace_id' => 0, 'uuid' => (string) Str::uuid(), 'name' => 'made on live']);

        expect((new Rollback)->savedOnLiveSince($target))->toBe([])
            ->and(RollbackPublishingReleaseAction::savedSinceNotice($target))->toBeNull();

        $this->travel(5)->minutes();
        ShadowableDraftableFixture::query()->withoutGlobalScopes()->where('name', 'later release')->firstOrFail()->update(['name' => 'saved on live since']);

        expect((new Rollback)->savedOnLiveSince($target))->toBe(['saved on live since'])
            ->and(RollbackPublishingReleaseAction::savedSinceNotice($target))->toContain('saved on live since');
    });

    it('can roll forward to restore rows a rollback undid', function (): void {
        $target = publishShadowableFixture('released');
        $later = publishShadowableFixture('later release');

        (new Rollback)->rollbackTo($target);
        (new Rollback)->rollbackTo($later->refresh());

        expect(DB::table('shadowable_draftable_fixtures')->where('name', 'later release')->whereNull('deleted_at')->exists())->toBeTrue();
    });

    // Outcome: visitors no longer get a stored page of what the rollback took off.
    it('clears the public cache for the rows a rollback changed', function (): void {
        $target = publishShadowableFixture('released');
        publishShadowableFixture('later release');

        InvalidatePublishedWorkspaceFrontendCacheAction::spy();

        (new Rollback)->rollbackTo($target);

        InvalidatePublishedWorkspaceFrontendCacheAction::spy()->shouldHaveReceived('handle')
            ->withArgs(fn (array $ids): bool => ($ids[ShadowableDraftableFixture::class] ?? []) !== []);
    });
});

describe('translation-only workspaces', function (): void {
    it('publishes a workspace that forked only a page translation', function (): void {
        $page = Page::factory()->create();
        $translation = Translation::factory()->translatable($page)->language(Language::factory()->create())
            ->create(['title' => 'Live title', 'content' => '<p>live</p>']);
        $workspace = Workspace::factory()->approved()->create();

        $translation->title = 'Approved title';
        (new CopyOnWriteAction)->cloneForEdit($translation, $workspace);

        (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

        expect(Translation::query()->withoutGlobalScopes()
            ->whereMorphedTo('translatable', $page)
            ->where('workspace_id', 0)
            ->pluck('title')->all())->toBe(['Approved title']);
    });

    it('clears the cached page when only its translation was published', function (): void {
        $page = Page::factory()->create();
        $translation = Translation::factory()->translatable($page)->language(Language::factory()->create())
            ->create(['title' => 'Live title']);
        $workspace = Workspace::factory()->approved()->create();

        $translation->title = 'Approved title';
        (new CopyOnWriteAction)->cloneForEdit($translation, $workspace);

        InvalidatePublishedWorkspaceFrontendCacheAction::spy();

        (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

        $published = [];
        InvalidatePublishedWorkspaceFrontendCacheAction::spy()->shouldHaveReceived('handle')
            ->withArgs(function (array $ids) use (&$published): bool {
                $published = $ids;

                return true;
            });

        $owners = array_map(
            static fn (Model $owner): mixed => $owner->getKey(),
            (new InvalidatePublishedWorkspaceFrontendCacheAction)->owningPageables($published),
        );

        expect($owners)->toBe([$page->getKey()]);
    });
});
