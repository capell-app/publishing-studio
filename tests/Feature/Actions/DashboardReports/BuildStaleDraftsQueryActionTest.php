<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\DashboardReports\BuildStaleDraftsQueryAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

uses(CreatesAdminUser::class);

/**
 * A site-scoped, non-global actor with a stable auth identifier.
 */
function staleDraftsSiteScopedActor(int $siteId, int $identifier = 999): Authenticatable
{
    return new readonly class($siteId, $identifier) implements Authenticatable
    {
        public function __construct(private int $siteId, private int $identifier) {}

        public function getAuthIdentifierName(): string
        {
            return 'id';
        }

        public function getAuthIdentifier(): int
        {
            return $this->identifier;
        }

        public function getAuthPasswordName(): string
        {
            return 'password';
        }

        public function getAuthPassword(): string
        {
            return '';
        }

        public function getRememberToken(): ?string
        {
            return null;
        }

        public function setRememberToken(mixed $value): void {}

        public function getRememberTokenName(): string
        {
            return 'remember_token';
        }

        public function isGlobalAdmin(): bool
        {
            return false;
        }

        /**
         * @return Collection<int, int>
         */
        public function getAssignedSiteIds(): Collection
        {
            return collect([$this->siteId]);
        }
    };
}

test('returns a Builder scoped to stale publishing-studio', function (): void {
    $this->actingAsAdmin();

    $freshOpen = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(3),
    ]);

    $staleOpen = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(30),
    ]);

    $staleInReview = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::InReview->value,
        'updated_at' => now()->subDays(20),
    ]);

    $staleButPublished = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Published->value,
        'updated_at' => now()->subDays(30),
    ]);

    $query = BuildStaleDraftsQueryAction::run(thresholdDays: 14, actor: auth()->user());

    expect($query)->toBeInstanceOf(Builder::class);

    $ids = $query->pluck('id')->all();

    expect($ids)->toContain($staleOpen->id)
        ->and($ids)->toContain($staleInReview->id)
        ->and($ids)->not->toContain($freshOpen->id)
        ->and($ids)->not->toContain($staleButPublished->id);
});

test('accepts a custom threshold', function (): void {
    $this->actingAsAdmin();

    $sevenDaysOld = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(7),
    ]);

    $query = BuildStaleDraftsQueryAction::run(thresholdDays: 5, actor: auth()->user());

    expect($query->pluck('id')->all())->toContain($sevenDaysOld->id);
});

test('limits stale drafts to the assigned site for a site-scoped editor', function (): void {
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();

    $workspaceA = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(30),
    ]);
    Page::factory()->site($siteA)->create(['workspace_id' => $workspaceA->id]);

    $workspaceB = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(30),
    ]);
    Page::factory()->site($siteB)->create(['workspace_id' => $workspaceB->id]);

    $actor = staleDraftsSiteScopedActor((int) $siteA->getKey());
    Auth::setUser($actor);

    $ids = BuildStaleDraftsQueryAction::run(thresholdDays: 14, actor: $actor)->pluck('id')->all();

    expect($ids)->toContain($workspaceA->id)
        ->and($ids)->not->toContain($workspaceB->id);
});

test('excludes page-less stale drafts created by another user from a site-scoped actor', function (): void {
    $site = Site::factory()->create();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();

    // Workspaces are created while a real User is authenticated (the activity
    // log causer must be a Model); the site-scoped actor is swapped in after.
    test()->actingAs($owner);

    // No linked Page rows at all: the branch that previously matched every
    // page-less workspace for every site-scoped actor.
    $ownPagelessWorkspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(30),
        'created_by' => $owner->getKey(),
    ]);

    $otherUserPagelessWorkspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(30),
        'created_by' => $otherUser->getKey(),
    ]);

    $unownedPagelessWorkspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(30),
    ]);
    Workspace::query()->whereKey($unownedPagelessWorkspace->getKey())->update(['created_by' => null]);

    $actor = staleDraftsSiteScopedActor((int) $site->getKey(), identifier: (int) $owner->getKey());
    Auth::setUser($actor);

    $ids = BuildStaleDraftsQueryAction::run(thresholdDays: 14, actor: $actor)->pluck('id')->all();

    expect($ids)->toContain($ownPagelessWorkspace->id)
        ->and($ids)->not->toContain($otherUserPagelessWorkspace->id)
        ->and($ids)->not->toContain($unownedPagelessWorkspace->id);
});

test('denies stale drafts entirely for an unauthenticated caller', function (): void {
    Auth::logout();

    Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(30),
    ]);

    expect(BuildStaleDraftsQueryAction::run(thresholdDays: 14)->pluck('id')->all())->toBe([]);
});
