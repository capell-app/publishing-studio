<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\InstallWorkspaceRolesAction;
use Capell\PublishingStudio\Actions\RequestReviewBulkAction;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\InvalidWorkspaceApprovalException;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\ApproveAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\RejectAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\RequestChangesAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\SubmitForApprovalAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)
    ->group('publishing-studio');

/**
 * A user holding only one of the package's workspace roles plus site membership,
 * with no hand-added Workspace record permissions: what the installer gives a site.
 */
function approvalRoundUser(string $workspaceRole, Site $site): User
{
    $user = User::factory()->create();
    $user->assignRole($workspaceRole);

    $siteRole = Role::findOrCreate('approval-round-site-member', 'web');
    $user->assignRole($siteRole);

    DB::table('model_has_roles')
        ->where('role_id', $siteRole->getKey())
        ->where('model_type', $user->getMorphClass())
        ->where('model_id', $user->getKey())
        ->update(['team_id' => $site->getKey()]);

    $siteId = $site->getKey();

    if (! is_int($siteId) && ! is_string($siteId)) {
        throw new LogicException('Expected the site key to be an integer or string.');
    }

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($siteId);
    $user->unsetRelation('roles');

    return $user;
}

/** @return array{0: Workspace, 1: Site} */
function approvalRoundWorkspace(int $requiredLevels = 2): array
{
    $site = Site::factory()->create();
    $workspace = Workspace::factory()->open()->create([
        'settings' => ['requiredApprovalLevels' => $requiredLevels],
    ]);
    Page::factory()->site($site)->create(['workspace_id' => $workspace->getKey()]);

    return [$workspace, $site];
}

/** @param  array<string, mixed>  $data */
function approvalRoundCall(User $actor, string $action, Workspace $workspace, array $data = []): void
{
    test()->actingAs($actor);

    livewire(ManagePublishingStudio::class)
        ->callAction(TestAction::make($action)->table($workspace->fresh()), data: $data)
        ->assertHasNoActionErrors();
}

function approvalRoundReviewerRole(): Role
{
    return Role::query()
        ->where('name', InstallWorkspaceRolesAction::ROLE_REVIEWER)
        ->where('guard_name', 'web')
        ->firstOrFail();
}

beforeEach(function (): void {
    InstallWorkspaceRolesAction::run();

    Route::get('/fake-frontend', fn (): string => 'ok')->name('capell-frontend.index');
    Route::get('/fake-frontend-page/{page?}', fn (): string => 'ok')->name('capell-frontend.page');
});

it('does not count an approval from a round that was sent back', function (string $sendBackAction): void {
    [$workspace, $site] = approvalRoundWorkspace();
    $editor = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_EDITOR, $site);
    $firstReviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);
    $secondReviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);
    $thirdReviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);

    approvalRoundCall($editor, SubmitForApprovalAction::class, $workspace);
    approvalRoundCall($firstReviewer, ApproveAction::class, $workspace, ['notes' => 'First round, level one']);
    approvalRoundCall($firstReviewer, $sendBackAction, $workspace, ['notes' => 'Please rework the intro']);

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Open);

    approvalRoundCall($editor, SubmitForApprovalAction::class, $workspace, ['notes' => 'Reworked']);
    approvalRoundCall($secondReviewer, ApproveAction::class, $workspace, ['notes' => 'Second round, first approval']);

    $workspace->refresh();

    expect($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and($workspace->approved_at)->toBeNull()
        ->and($workspace->approvals()->where('action', WorkspaceApprovalActionEnum::Approved->value)->latest('id')->value('level'))->toBe(1);

    approvalRoundCall($thirdReviewer, ApproveAction::class, $workspace, ['notes' => 'Second round, second approval']);

    $workspace->refresh();

    expect($workspace->status)->toBe(WorkspaceStatusEnum::Approved)
        ->and($workspace->approvals()->where('action', WorkspaceApprovalActionEnum::Approved->value)->orderBy('id')->pluck('level')->all())
        ->toBe([1, 1, 2]);
})->with([
    'request changes' => RequestChangesAction::class,
    'reject' => RejectAction::class,
]);

it('starts a fresh review round when an editor requests review in bulk from Stale Drafts', function (): void {
    [$workspace, $site] = approvalRoundWorkspace();
    $editor = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_EDITOR, $site);
    $firstReviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);
    $secondReviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);
    $thirdReviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);

    approvalRoundCall($editor, SubmitForApprovalAction::class, $workspace);
    approvalRoundCall($firstReviewer, ApproveAction::class, $workspace, ['notes' => 'Level one of the first round']);
    approvalRoundCall($secondReviewer, RequestChangesAction::class, $workspace, ['notes' => 'Rewrite the summary']);

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Open)
        ->and(Gate::forUser($editor)->allows('update', $workspace))->toBeTrue();

    test()->actingAs($editor);
    $result = RequestReviewBulkAction::run(new EloquentCollection([$workspace->refresh()]), $editor);

    $workspace->refresh();

    expect($result)->toBe(['requested' => 1, 'skipped' => 0])
        ->and($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and($workspace->submitted_at)->not->toBeNull()
        ->and($workspace->nextApprovalLevel())->toBe(1);

    approvalRoundCall($thirdReviewer, ApproveAction::class, $workspace, ['notes' => 'First approval of the rewrite']);

    $workspace->refresh();

    expect($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and($workspace->approved_at)->toBeNull()
        ->and($workspace->approvals()->where('action', WorkspaceApprovalActionEnum::Approved->value)->latest('id')->value('level'))->toBe(1)
        ->and($workspace->nextApprovalLevel())->toBe(2);
});

it('does not let one reviewer give two approval levels in the same round', function (): void {
    [$workspace, $site] = approvalRoundWorkspace();
    $editor = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_EDITOR, $site);
    $reviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);

    approvalRoundCall($editor, SubmitForApprovalAction::class, $workspace);
    approvalRoundCall($reviewer, ApproveAction::class, $workspace, ['notes' => 'Level one']);

    $workspace->refresh();

    expect(Gate::forUser($reviewer)->allows('approve', $workspace))->toBeFalse();

    test()->actingAs($reviewer);

    livewire(ManagePublishingStudio::class)
        ->assertActionHidden(TestAction::make(ApproveAction::class)->table($workspace));

    expect(fn () => $workspace->approve($reviewer, 2, 'Level two by the same person'))
        ->toThrow(InvalidWorkspaceApprovalException::class);

    $workspace->refresh();

    expect($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and($workspace->approvals()->where('action', WorkspaceApprovalActionEnum::Approved->value)->count())->toBe(1);
});

it('lets a reviewer who approved an earlier round approve the resubmitted round once', function (): void {
    [$workspace, $site] = approvalRoundWorkspace();
    $editor = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_EDITOR, $site);
    $reviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);

    approvalRoundCall($editor, SubmitForApprovalAction::class, $workspace);
    approvalRoundCall($reviewer, ApproveAction::class, $workspace);
    approvalRoundCall($reviewer, RequestChangesAction::class, $workspace, ['notes' => 'Tighten the summary']);
    approvalRoundCall($editor, SubmitForApprovalAction::class, $workspace);

    expect(Gate::forUser($reviewer)->allows('approve', $workspace->refresh()))->toBeTrue();

    approvalRoundCall($reviewer, ApproveAction::class, $workspace);

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and(Gate::forUser($reviewer)->allows('approve', $workspace))->toBeFalse();
});

it('keeps an approved round closed to edits until the workspace is sent back and resubmitted', function (): void {
    [$workspace, $site] = approvalRoundWorkspace();
    $editor = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_EDITOR, $site);
    $reviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);

    expect(Gate::forUser($editor)->allows('update', $workspace))->toBeTrue();

    approvalRoundCall($editor, SubmitForApprovalAction::class, $workspace);
    approvalRoundCall($reviewer, ApproveAction::class, $workspace);

    expect(Gate::forUser($editor)->allows('update', $workspace->refresh()))->toBeFalse();

    approvalRoundCall($reviewer, RequestChangesAction::class, $workspace, ['notes' => 'One more pass']);

    expect(Gate::forUser($editor)->allows('update', $workspace->refresh()))->toBeTrue();
});

it('refuses a model approval outside review or at a level out of turn', function (): void {
    $submitter = User::factory()->create();
    $firstReviewer = User::factory()->create();
    $secondReviewer = User::factory()->create();
    $workspace = Workspace::factory()->open()->create();

    expect(fn () => $workspace->approve($firstReviewer, 1))
        ->toThrow(InvalidWorkspaceApprovalException::class);

    $workspace->submitForApproval($submitter);
    $workspace->approve($firstReviewer, 1);
    $workspace->requestChanges($firstReviewer, 2, 'Rework');
    $workspace->submitForApproval($submitter);

    expect(fn () => $workspace->approve($secondReviewer, 2))
        ->toThrow(InvalidWorkspaceApprovalException::class);

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::InReview);
});

it('lets a reviewer-only user open a workspace and approve it', function (): void {
    [$workspace, $site] = approvalRoundWorkspace(requiredLevels: 1);
    $editor = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_EDITOR, $site);
    $reviewer = approvalRoundUser(InstallWorkspaceRolesAction::ROLE_REVIEWER, $site);

    approvalRoundCall($editor, SubmitForApprovalAction::class, $workspace);

    $workspace->refresh();

    expect(Gate::forUser($reviewer)->allows('viewAny', Workspace::class))->toBeTrue()
        ->and(Gate::forUser($reviewer)->allows('view', $workspace))->toBeTrue();

    test()->actingAs($reviewer);

    livewire(ManagePublishingStudio::class)
        ->assertCanSeeTableRecords([$workspace]);

    approvalRoundCall($reviewer, ApproveAction::class, $workspace, ['notes' => 'Checked']);

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Approved);
});

it('grants Workspace record permissions to existing workspace roles on upgrade without creating roles', function (): void {
    $reviewerRole = approvalRoundReviewerRole();
    $reviewerRole->revokePermissionTo(['ViewAny:Workspace', 'View:Workspace', 'Create:Workspace', 'Update:Workspace']);
    Role::findByName(InstallWorkspaceRolesAction::ROLE_EDITOR, 'web')->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(approvalRoundReviewerRole()->hasPermissionTo('View:Workspace'))->toBeFalse();

    $migration = require dirname(__DIR__, 5) . '/database/migrations/2026_11_12_120000_grant_workspace_record_permissions_to_workspace_roles.php';
    $migration->up();
    $migration->up();

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    $reviewerRole = approvalRoundReviewerRole();

    expect($reviewerRole->hasPermissionTo('ViewAny:Workspace'))->toBeTrue()
        ->and($reviewerRole->hasPermissionTo('View:Workspace'))->toBeTrue()
        ->and($reviewerRole->hasPermissionTo('Update:Workspace'))->toBeTrue()
        ->and($reviewerRole->hasPermissionTo(InstallWorkspaceRolesAction::PERMISSION_APPROVE))->toBeTrue()
        ->and(Role::query()->where('name', InstallWorkspaceRolesAction::ROLE_EDITOR)->exists())->toBeFalse();
});
