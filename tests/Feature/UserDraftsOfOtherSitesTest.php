<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\PreviewLinksRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\VersionsRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\WorkspaceApprovalsRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\WorkspaceFieldCommentsRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\WorkspacesRelationManager;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Models\WorkspaceFieldComment;
use Capell\PublishingStudio\Publisher;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

// Catches: the page of a colleague in Users that tells somebody who looks after one site about drafts of another.
beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->alpha = Site::factory()->createOne(['name' => 'Alpha']);
    $this->beta = Site::factory()->createOne(['name' => 'Beta']);
    $this->colleague = User::factory()->createOne();

    // They worked on Beta before. Somebody who still does is opened only by people who look after Beta as well.
    $this->colleague->assignRoleForSite($this->alpha, Role::findOrCreate('writes', 'web'));

    // On each site one draft that is open and one that was published, whose page has left it.
    foreach (['Alpha' => $this->alpha, 'Beta' => $this->beta] as $name => $site) {
        $this->{$name} = [
            WorkspacesRelationManager::class => [],
            WorkspaceApprovalsRelationManager::class => [],
            WorkspaceFieldCommentsRelationManager::class => [],
            PreviewLinksRelationManager::class => [],
            VersionsRelationManager::class => [],
        ];

        foreach (['open', 'published'] as $state) {
            foreach (colleaguesWorkOn($site, $this->colleague, $name . ' ' . $state, $state === 'published') as $list => $record) {
                $this->{$name}[$list][] = $record;
            }
        }
    }
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/** @return array<class-string, Model> the record of each list */
function colleaguesWorkOn(Site $site, User $colleague, string $draft, bool $published): array
{
    $page = Page::factory()->withTranslations()->createOne(['site_id' => $site->id]);
    $workspace = Workspace::factory()->approved()->createOne(['name' => $draft . ' draft']);
    $workspace->forceFill(['created_by' => $colleague->id, 'updated_by' => $colleague->id])->saveQuietly();
    (new CopyOnWriteAction)->cloneForEdit($page->fill(['name' => $draft]), $workspace);

    $of = static fn (string $morph): array => ['workspace_id' => $workspace->id, $morph . '_type' => $colleague->getMorphClass(), $morph . '_id' => $colleague->id];
    $records = [
        WorkspaceApprovalsRelationManager::class => WorkspaceApproval::query()->create([...$of('actionable'), 'level' => 1, 'action' => WorkspaceApprovalActionEnum::Approved]),
        WorkspaceFieldCommentsRelationManager::class => WorkspaceFieldComment::query()->create([...$of('author'), 'entity_type' => Workspace::class, 'entity_uuid' => $workspace->uuid, 'field_path' => 'name', 'body' => $draft . ' comment']),
        PreviewLinksRelationManager::class => PreviewLink::query()->create([...$of('issued_by'), 'token' => PreviewLink::generateToken(), 'issued_at' => now(), 'expires_at' => now()->addDay()]),
    ];

    if ($published) {
        $version = (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
        $version->forceFill(['published_by_type' => $colleague->getMorphClass(), 'published_by_id' => $colleague->id])->save();
        $workspace->refresh()->forceFill(['updated_by' => $colleague->id])->saveQuietly();
        $records[VersionsRelationManager::class] = $version;
    }

    return [WorkspacesRelationManager::class => $workspace, ...$records];
}

/** @param  list<string>  $permissions */
function signInForUsersOf(Site $site, array $permissions): User
{
    $permissions = ['ViewAny:User', 'View:User', 'Update:User', ...$permissions];

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    $person = User::factory()->createOne();
    $person->assignRoleForSite($site, Role::findOrCreate('looks-after-people', 'web')->syncPermissions($permissions));
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    test()->actingAs($person);

    return $person;
}

dataset('the five lists', [
    'drafts' => [WorkspacesRelationManager::class, 2],
    'approvals' => [WorkspaceApprovalsRelationManager::class, 2],
    'comments' => [WorkspaceFieldCommentsRelationManager::class, 2],
    'preview links' => [PreviewLinksRelationManager::class, 2],
    'versions' => [VersionsRelationManager::class, 1],
]);

it('shows somebody of one site what a colleague did there, and nothing of another site', function (string $list, int $onAlpha): void {
    signInForUsersOf($this->alpha, ['ViewAny:Workspace', 'View:Workspace']);

    Livewire::test($list, ['ownerRecord' => $this->colleague, 'pageClass' => EditUser::class])
        ->loadTable()
        ->assertCanSeeTableRecords($this->Alpha[$list])
        ->assertCanNotSeeTableRecords($this->Beta[$list])
        ->assertDontSee('Beta open')
        ->assertDontSee('Beta published')
        ->assertCountTableRecords($onAlpha);
})->with('the five lists');

it('shows somebody of the whole install what a colleague did on every site', function (string $list, int $onAlpha): void {
    test()->actingAsAdmin();

    Livewire::test($list, ['ownerRecord' => $this->colleague, 'pageClass' => EditUser::class])
        ->loadTable()
        ->assertCanSeeTableRecords([...$this->Alpha[$list], ...$this->Beta[$list]])
        ->assertCountTableRecords($onAlpha * 2);
})->with('the five lists');

it('counts on the page of a colleague only what the person who looks may see', function (Closure $signIn, int $drafts, int $versions): void {
    $signIn($this->alpha);

    $page = Livewire::test(EditUser::class, ['record' => $this->colleague->getRouteKey()])->assertOk();

    foreach (['workspaces' => $drafts, 'approvals' => $drafts, 'field_comments' => $drafts, 'preview_links' => $drafts, 'versions' => $versions] as $list => $count) {
        $page->assertSee(__('capell-publishing-studio::workspace.user_bridge.' . $list) . ': ' . $count);
    }
})->with([
    'of one site' => [fn (Site $site): User => signInForUsersOf($site, ['ViewAny:Workspace', 'View:Workspace']), 2, 1],
    'of the whole install' => [fn (Site $site): mixed => test()->actingAsAdmin(), 4, 2],
]);

it('shows neither lists nor counts to somebody who may not see drafts', function (): void {
    signInForUsersOf($this->alpha, []);

    $page = Livewire::test(EditUser::class, ['record' => $this->colleague->getRouteKey()])->assertOk()
        ->assertDontSee(__('capell-publishing-studio::workspace.user_bridge.content_workflow'));

    $screen = $page->instance();
    assert($screen instanceof EditUser);

    expect($screen->getRelationManagers())->not->toContain(
        WorkspacesRelationManager::class,
    )->not->toContain(WorkspaceApprovalsRelationManager::class)
        ->not->toContain(WorkspaceFieldCommentsRelationManager::class)
        ->not->toContain(PreviewLinksRelationManager::class)
        ->not->toContain(VersionsRelationManager::class);
});

it('offers the lists to somebody who may see drafts', function (): void {
    signInForUsersOf($this->alpha, ['ViewAny:Workspace', 'View:Workspace']);

    $screen = Livewire::test(EditUser::class, ['record' => $this->colleague->getRouteKey()])->assertOk()->instance();
    assert($screen instanceof EditUser);

    expect($screen->getRelationManagers())
        ->toContain(WorkspacesRelationManager::class, VersionsRelationManager::class);
});

it('leaves a version without a draft to people of the whole install', function (): void {
    $version = Version::query()->create([
        'uuid' => (string) str()->uuid(), 'number' => 900, 'name' => 'Made by an import', 'manifest' => [], 'published_at' => now(),
        'published_by_type' => $this->colleague->getMorphClass(), 'published_by_id' => $this->colleague->id,
    ]);
    $list = fn () => Livewire::test(VersionsRelationManager::class, ['ownerRecord' => $this->colleague, 'pageClass' => EditUser::class])->loadTable();

    signInForUsersOf($this->alpha, ['ViewAny:Workspace', 'View:Workspace']);
    $list()->assertCanNotSeeTableRecords([$version]);

    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    test()->actingAsAdmin();
    $list()->assertCanSeeTableRecords([$version]);
});
