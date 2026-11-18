<?php

declare(strict_types=1);

use Capell\PublishingStudio\Bridges\PublishingStudioEditableRegionApprovalWorkflow;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Tests\Integration\Fixtures\ShadowableDraftableFixture;
use Capell\PublishingStudio\Tests\Integration\Fixtures\UuidlessDraftableFixture;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceRegistry;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Schema::create('shadowable_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
        $table->softDeletes();
    });

    Schema::create('uuidless_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0);
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0);
        $table->string('slug');
        $table->string('name');
        $table->timestamps();
        $table->unique(['workspace_id', 'slug']);
    });
    WorkspaceRegistry::register(UuidlessDraftableFixture::class, naturalKey: ['slug']);

    // Everything is allowed, except `update` on a workspace once a test turns that off.
    config()->set('test-gate.deny_update', false);
    Gate::before(static fn (mixed $user, string $ability): bool => ! ($ability === 'update' && config('test-gate.deny_update') === true));
    WorkspaceContext::clear();
});

afterEach(function (): void {
    Schema::dropIfExists('shadowable_draftable_fixtures');
    Schema::dropIfExists('uuidless_draftable_fixtures');
    WorkspaceContext::clear();
});

function liveInlineRow(string $name): ShadowableDraftableFixture
{
    return ShadowableDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => 0,
        'shadowed_by_workspace_id' => 0,
        'uuid' => (string) Str::uuid(),
        'name' => $name,
    ]);
}

function saveInline(Model $record, User $editor, string $name, string $url = 'https://example.test/about'): string
{
    return (new PublishingStudioEditableRegionApprovalWorkflow)->saveForApproval(
        $record,
        $editor,
        $url,
        static function (Model $target) use ($name): void {
            $target->setAttribute('name', $name);
        },
    );
}

function nameInWorkspace(Workspace $workspace, string $uuid): ?string
{
    $name = ShadowableDraftableFixture::query()->withoutGlobalScopes()
        ->where('workspace_id', $workspace->id)->where('uuid', $uuid)->value('name');

    return is_string($name) ? $name : null;
}

it("keeps a second inline edit of the same row in the editor's one workspace with one approval request", function (): void {
    $editor = User::factory()->createOne();
    $row = liveInlineRow('Original');

    saveInline($row, $editor, 'First edit');
    saveInline($row->refresh(), $editor, 'Second edit');

    $workspace = Workspace::query()->sole();

    expect(Workspace::query()->count())->toBe(1)
        ->and($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and($workspace->approvals()->where('action', WorkspaceApprovalActionEnum::Submitted->value)->count())->toBe(1)
        ->and(nameInWorkspace($workspace, $row->uuid))->toBe('Second edit')
        ->and(ShadowableDraftableFixture::query()->withoutGlobalScopes()->where('uuid', $row->uuid)->count())->toBe(2)
        ->and(ShadowableDraftableFixture::query()->withoutGlobalScopes()->whereKey($row->id)->value('name'))->toBe('Original');
});

it('edits other rows in the same workspace too, and gives a different editor their own', function (): void {
    $editor = User::factory()->createOne();
    $other = User::factory()->createOne();
    $first = liveInlineRow('First');
    $second = liveInlineRow('Second');

    saveInline($first, $editor, 'First edited');
    saveInline($second, $editor, 'Second edited');
    saveInline(liveInlineRow('Third'), $other, 'Third edited');

    expect(Workspace::query()->count())->toBe(2)
        ->and(Workspace::query()->where('created_by', $editor->getKey())->count())->toBe(1);
});

it('does not write into a workspace whose reviewers have already decided, and opens a new one', function (): void {
    $editor = User::factory()->createOne();
    $reviewer = User::factory()->createOne();
    $first = liveInlineRow('First');

    saveInline($first, $editor, 'First edited');
    $decided = Workspace::query()->sole();
    $decided->approve($reviewer, 1);

    saveInline(liveInlineRow('Another'), $editor, 'Another edited');

    expect(Workspace::query()->count())->toBe(2)
        ->and(Workspace::query()->whereKeyNot($decided->id)->sole()->status)->toBe(WorkspaceStatusEnum::InReview);
});

it('saves an already-forked record into its own workspace and submits that one, not a new empty workspace', function (): void {
    $editor = User::factory()->createOne();
    $workspace = Workspace::factory()->create(['created_by' => $editor->getKey()]);
    $live = liveInlineRow('Original');
    WorkspaceContext::runWith($workspace, function () use ($live): void {
        $live->name = 'Forked';
        $live->save();
    });
    $forked = ShadowableDraftableFixture::query()->withoutGlobalScopes()
        ->where('workspace_id', $workspace->id)->where('uuid', $live->uuid)->firstOrFail();

    saveInline($forked, $editor, 'Edited while previewing');

    expect(Workspace::query()->count())->toBe(1)
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and(nameInWorkspace($workspace, $live->uuid))->toBe('Edited while previewing')
        ->and($workspace->approvals()->where('action', WorkspaceApprovalActionEnum::Submitted->value)->count())->toBe(1);
});

it('refuses to edit a record that lives in a published workspace', function (): void {
    $editor = User::factory()->createOne();
    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Published->value]);
    $record = ShadowableDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => $workspace->id,
        'shadowed_by_workspace_id' => 0,
        'uuid' => (string) Str::uuid(),
        'name' => 'In published',
    ]);

    expect(fn (): string => saveInline($record, $editor, 'Too late'))->toThrow(HttpException::class);
    expect(Workspace::query()->count())->toBe(1);
});

it('keeps a second edit of a row without a uuid in the same workspace, matching it by its natural key', function (): void {
    $editor = User::factory()->createOne();
    $row = UuidlessDraftableFixture::unguarded(static fn (): UuidlessDraftableFixture => UuidlessDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => 0, 'shadowed_by_workspace_id' => 0, 'slug' => 'about', 'name' => 'Original',
    ]));

    saveInline($row, $editor, 'First edit');
    saveInline($row->refresh(), $editor, 'Second edit');

    $workspace = Workspace::query()->sole();
    $copies = UuidlessDraftableFixture::query()->withoutGlobalScopes()->where('slug', 'about')->get();

    expect($copies)->toHaveCount(2)
        ->and($copies->firstWhere('workspace_id', $workspace->id)?->name)->toBe('Second edit')
        ->and($copies->firstWhere('workspace_id', 0)?->name)->toBe('Original');
});

it('keeps reusing the workspace across a changes-requested round and a later edit of the same row', function (): void {
    $editor = User::factory()->createOne();
    $reviewer = User::factory()->createOne();
    $row = liveInlineRow('Original');

    saveInline($row, $editor, 'First edit');
    Workspace::query()->sole()->requestChanges($reviewer, 1, 'Please reword');
    saveInline($row->refresh(), $editor, 'Second edit');
    saveInline($row->refresh(), $editor, 'Third edit');

    $workspace = Workspace::query()->sole();

    expect($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and(nameInWorkspace($workspace, $row->uuid))->toBe('Third edit');
});

it('answers 409 rather than failing when another editor\'s workspace already holds the row', function (): void {
    $editor = User::factory()->createOne();
    $other = User::factory()->createOne();
    $row = liveInlineRow('Original');

    saveInline($row, $other, 'Theirs');

    expect(fn (): string => saveInline($row->refresh(), $editor, 'Mine'))->toThrow(HttpException::class);
    // The refused attempt leaves no half-made workspace behind.
    expect(Workspace::query()->where('created_by', $editor->getKey())->count())->toBe(0);
});

it('gives each page its own inline workspace for the same editor', function (): void {
    $editor = User::factory()->createOne();

    saveInline(liveInlineRow('One'), $editor, 'One edited', 'https://example.test/about');
    saveInline(liveInlineRow('Two'), $editor, 'Two edited', 'https://example.test/contact');
    saveInline(liveInlineRow('Three'), $editor, 'Three edited', 'https://other.test/about');

    expect(Workspace::query()->count())->toBe(3);
});

it('refuses to write into, or submit, someone else\'s workspace the editor is only previewing', function (): void {
    config()->set('test-gate.deny_update', true);
    $owner = User::factory()->createOne();
    $intruder = User::factory()->createOne();
    $workspace = Workspace::factory()->create(['created_by' => $owner->getKey()]);
    $record = ShadowableDraftableFixture::query()->withoutGlobalScopes()->create([
        'workspace_id' => $workspace->id,
        'shadowed_by_workspace_id' => 0,
        'uuid' => (string) Str::uuid(),
        'name' => 'Owner draft',
    ]);

    expect(fn (): string => saveInline($record, $intruder, 'Intruder edit'))->toThrow(HttpException::class);

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Open)
        ->and(nameInWorkspace($workspace, $record->uuid))->toBe('Owner draft');
});

it('keys the inline workspace by a sha256 digest of the page host and path', function (): void {
    $editor = User::factory()->createOne();

    saveInline(liveInlineRow('Original'), $editor, 'Edited', 'https://example.test/about?preview=1');

    $pageKey = substr(hash('sha256', 'example.test|/about'), 0, 10);

    expect(Workspace::query()->sole()->slug)->toStartWith('inline-editor-' . $pageKey . '-');
});

it('opens a new workspace rather than reusing one keyed by the earlier sha1 page key', function (): void {
    $editor = User::factory()->createOne();
    $legacyKey = substr(hash('sha1', 'example.test|/about'), 0, 10);
    $legacy = Workspace::factory()->create([
        'created_by' => $editor->getKey(),
        'slug' => 'inline-editor-' . $legacyKey . '-20261111000000-legacy',
        'status' => WorkspaceStatusEnum::Open,
    ]);

    saveInline(liveInlineRow('Original'), $editor, 'Edited');

    $current = Workspace::query()->whereKeyNot($legacy->getKey())->sole();

    expect(Workspace::query()->count())->toBe(2)
        ->and($current->slug)->toStartWith('inline-editor-' . substr(hash('sha256', 'example.test|/about'), 0, 10) . '-')
        ->and($legacy->refresh()->status)->toBe(WorkspaceStatusEnum::Open);
});
