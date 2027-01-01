<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\PublishingStudio\Actions\DescribeWorkspaceSignOffsAction;
use Capell\PublishingStudio\Actions\InstallWorkspaceRolesAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\InvalidWorkspaceApprovalException;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Support\WorkspaceApprovers;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('publishing-studio');

/** Somebody with one of the package's workspace roles who works on this site. */
function signOffPerson(string $name, string $role, Site $site, bool $mayOpenAdmin = true): User
{
    $person = User::factory()->create(['name' => $name]);
    $person->syncRoles([$role, ...($mayOpenAdmin ? [Role::findOrCreate('panel_user', 'web')] : [])]);
    DB::table('model_has_roles')->insert([
        'team_id' => $site->id,
        'role_id' => Role::findOrCreate('sign-off-site-member', 'web')->id,
        'model_type' => $person->getMorphClass(),
        'model_id' => $person->id,
    ]);

    return $person;
}

function signOffAdministrator(string $name = 'Olga Owner'): User
{
    $person = User::factory()->create(['name' => $name]);
    $person->assignRole(Role::findOrCreate('super_admin', 'web'));

    return $person;
}

/** @param array<string, int>|null $settings */
function signOffWorkspace(User $author, Site $site, ?array $settings = null): Workspace
{
    $workspace = Workspace::factory()->open()->create(['settings' => $settings]);
    $workspace->forceFill(['created_by' => $author->id])->saveQuietly();
    Page::factory()->site($site)->create(['workspace_id' => $workspace->id]);

    return $workspace;
}

/** What the message after an action said, title and body. */
function signOffSaid(): string
{
    resolve(NotificationMailbox::class)->flush();
    $screen = new Notifications;
    $screen->mount();
    $screen->pullNotifications();

    $last = $screen->notifications->last();

    return $last instanceof Notification ? trim($last->getTitle() . ' ' . $last->getBody()) : '';
}

function signOffDo(User $person, string $action, Workspace $workspace): string
{
    test()->actingAs($person);
    livewire(ManagePublishingStudio::class)
        ->callAction(TestAction::make($action)->table($workspace->refresh()))
        ->assertHasNoActionErrors();
    $workspace->refresh();

    return signOffSaid();
}

beforeEach(function (): void {
    InstallWorkspaceRolesAction::run();
    $this->site = Site::factory()->create();
});

it('lets the only owner of a site approve and says that it is their own work', function (): void {
    // Bug caught: two people were asked for, the owner read "Workspace approved." and nothing could be published.
    $owner = signOffAdministrator();
    $workspace = signOffWorkspace($owner, $this->site);
    $mayApprove = (string) __('capell-publishing-studio::workspace.approval.author_may');

    expect(signOffDo($owner, 'submitForApproval', $workspace))->toContain($mayApprove);

    livewire(ManagePublishingStudio::class)
        ->mountAction(TestAction::make('approve')->table($workspace))
        ->assertMountedActionModalSee($mayApprove);

    $said = signOffDo($owner, 'approve', $workspace);

    expect($workspace->status)->toBe(WorkspaceStatusEnum::Approved)
        ->and($workspace->approved_at)->not->toBeNull()
        ->and($said)->toContain(__('capell-admin::workspace.notifications.approved'))
        ->and($said)->toContain(__('capell-publishing-studio::workspace.approval.publish_next'));
});

it('asks for one sign-off where nobody set a number, and keeps a number that was set', function (): void {
    $workspace = Workspace::factory()->create(['settings' => null]);
    DB::table('workspaces')->where('id', $workspace->id)->update(['settings' => null]);
    expect($workspace->refresh()->requiredApprovalLevels())->toBe(1);

    DB::table('workspaces')->where('id', $workspace->id)->update(['settings' => '{}']);
    expect($workspace->refresh()->requiredApprovalLevels())->toBe(1);

    DB::table('workspaces')->where('id', $workspace->id)->update(['settings' => '{"required_approval_levels":2}']);
    expect($workspace->refresh()->requiredApprovalLevels())->toBe(2);
});

it('refuses the author while somebody else may approve, and names them', function (): void {
    $author = signOffPerson('Ann Author', InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER, $this->site);
    $other = signOffPerson('Bob Boss', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    $workspace = signOffWorkspace($author, $this->site);

    $said = signOffDo($author, 'submitForApproval', $workspace);

    expect($said)->toContain('Bob Boss')
        ->and($said)->toContain(__('capell-publishing-studio::workspace.approval.author_waits'))
        ->and(Gate::forUser($author)->denies('approve', $workspace))->toBeTrue()
        ->and(Gate::forUser($other)->allows('approve', $workspace))->toBeTrue();

    livewire(ManagePublishingStudio::class)
        ->assertActionHidden(TestAction::make('approve')->table($workspace))
        ->mountAction(TestAction::make('signOffs')->table($workspace))
        ->assertMountedActionModalSee('Bob Boss');

    signOffDo($other, 'approve', $workspace);
    expect($workspace->status)->toBe(WorkspaceStatusEnum::Approved);
});

it('holds for an administrator too, who passes every policy', function (): void {
    $author = signOffAdministrator();
    $workspace = signOffWorkspace($author, $this->site);
    signOffDo($author, 'submitForApproval', $workspace);
    expect(WorkspaceApprovers::mayApprove($author, $workspace))->toBeTrue();

    $other = signOffAdministrator('Bob Boss');

    expect(WorkspaceApprovers::mayApprove($author, $workspace))->toBeFalse()
        ->and(WorkspaceApprovers::mayApprove($other, $workspace))->toBeTrue()
        ->and(fn () => $workspace->approve($author))->toThrow(InvalidWorkspaceApprovalException::class)
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::InReview);
    livewire(ManagePublishingStudio::class)->assertActionHidden(TestAction::make('approve')->table($workspace));
});

it('counts whoever sent the workspace for approval as its author too', function (): void {
    $maker = signOffPerson('Ann Author', InstallWorkspaceRolesAction::ROLE_EDITOR, $this->site);
    $sender = signOffPerson('Sam Sender', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    $workspace = signOffWorkspace($maker, $this->site);
    signOffDo($sender, 'submitForApproval', $workspace);

    // Nobody else may approve yet, so the sender may.
    expect(Gate::forUser($sender)->allows('approve', $workspace))->toBeTrue();

    signOffPerson('Bob Boss', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    expect(Gate::forUser($sender)->allows('approve', $workspace))->toBeFalse();
});

it('gives nobody the right to approve who does not have it, also when no one else may', function (): void {
    $author = signOffPerson('Ed Editor', InstallWorkspaceRolesAction::ROLE_EDITOR, $this->site);
    $elsewhere = signOffPerson('Eve Elsewhere', InstallWorkspaceRolesAction::ROLE_REVIEWER, Site::factory()->create());
    $workspace = signOffWorkspace($author, $this->site);

    $said = signOffDo($author, 'submitForApproval', $workspace);

    expect(Gate::forUser($author)->denies('approve', $workspace))->toBeTrue()
        ->and(Gate::forUser($author)->denies('signOff', $workspace))->toBeTrue()
        ->and(Gate::forUser($elsewhere)->denies('approve', $workspace))->toBeTrue()
        ->and(WorkspaceApprovers::next($workspace))->toBeEmpty()
        ->and($said)->toContain(trans_choice('capell-publishing-studio::workspace.approval.nobody_left', 1, ['count' => 1]));
    livewire(ManagePublishingStudio::class)->assertActionHidden(TestAction::make('approve')->table($workspace));
});

it('asks for the roles people hold on the site of the pages, not on the one selected', function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $elsewhere = Site::factory()->create();
    $reviewer = Role::query()->where('name', InstallWorkspaceRolesAction::ROLE_REVIEWER)->sole();
    $on = static function (string $name, Site $site) use ($reviewer): User {
        $person = User::factory()->create(['name' => $name]);
        PermissionTeamContext::run($site->id, fn () => $person->assignRole($reviewer, Role::findOrCreate('panel_user', 'web')), $person);

        return $person;
    };
    $author = $on('Ann Author', $this->site);
    $on('Eve Elsewhere', $elsewhere);
    $workspace = signOffWorkspace($author, $this->site);
    $workspace->submitForApproval($author);

    $mayAuthor = fn (): bool => PermissionTeamContext::run($this->site->id, fn (): bool => WorkspaceApprovers::mayApprove($author, $workspace), $author);

    // Eve holds the right on another site only, so nobody else may approve here.
    expect($mayAuthor())->toBeTrue()
        ->and(WorkspaceApprovers::next($workspace)->pluck('name')->all())->toBe(['Ann Author']);

    $on('Bob Boss', $this->site);
    expect($mayAuthor())->toBeFalse()
        ->and(WorkspaceApprovers::next($workspace)->pluck('name')->all())->toBe(['Bob Boss']);
});

// Outcome: on a site with a role model of its own, the right people are asked to approve.
it('asks the role model that the application uses', function (): void {
    $model = new class extends Role
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        /** @var list<string> */
        public static array $asked = [];

        protected $table = 'roles';

        #[Override]
        public function newEloquentBuilder($query)
        {
            self::$asked[] = 'asked';

            return parent::newEloquentBuilder($query);
        }
    };
    $author = signOffPerson('Ann Author', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    $workspace = signOffWorkspace($author, $this->site);
    $workspace->submitForApproval($author);

    $registrar = resolve(PermissionRegistrar::class);
    $before = $registrar->getRoleClass();
    $registrar->setRoleClass($model::class);
    $model::$asked = [];

    try {
        WorkspaceApprovers::next($workspace);
        expect($model::$asked)->not->toBeEmpty();
    } finally {
        $registrar->setRoleClass($before);
    }
});

it('says after a first sign-off how many are still needed and from whom', function (): void {
    // Bug caught: the message was "Workspace approved." while the workspace stayed in review.
    $author = signOffPerson('Ann Author', InstallWorkspaceRolesAction::ROLE_EDITOR, $this->site);
    $first = signOffPerson('Bob Boss', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    $second = signOffPerson('Cat Chief', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    $workspace = signOffWorkspace($author, $this->site, ['required_approval_levels' => 2]);
    signOffDo($author, 'submitForApproval', $workspace);

    $said = signOffDo($first, 'approve', $workspace);

    expect($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and($said)->toContain(__('capell-publishing-studio::workspace.approval.given', ['given' => 1, 'needed' => 2]))
        ->and($said)->toContain('Cat Chief')
        ->and($said)->not->toContain('Bob Boss')
        ->and($said)->not->toContain(__('capell-admin::workspace.notifications.approved'));

    signOffDo($second, 'approve', $workspace);
    expect($workspace->status)->toBe(WorkspaceStatusEnum::Approved);
});

it('says that nobody is left when more sign-offs are asked for than people may give', function (): void {
    $owner = signOffAdministrator();
    $workspace = signOffWorkspace($owner, $this->site, ['required_approval_levels' => 2]);
    signOffDo($owner, 'submitForApproval', $workspace);

    expect(signOffDo($owner, 'approve', $workspace))
        ->toContain(trans_choice('capell-publishing-studio::workspace.approval.nobody_left', 1, ['count' => 1]))
        ->and($workspace->status)->toBe(WorkspaceStatusEnum::InReview)
        ->and(WorkspaceApprovers::mayApprove($owner, $workspace))->toBeFalse()
        ->and(fn () => $workspace->approve($owner))->toThrow(InvalidWorkspaceApprovalException::class);
});

it('lets the author give the last of several sign-offs when everybody else has given theirs', function (): void {
    $author = signOffPerson('Ann Author', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    $other = signOffPerson('Bob Boss', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    $workspace = signOffWorkspace($author, $this->site, ['required_approval_levels' => 2]);
    signOffDo($author, 'submitForApproval', $workspace);
    expect(Gate::forUser($author)->denies('approve', $workspace))->toBeTrue();

    signOffDo($other, 'approve', $workspace);
    expect(Gate::forUser($author)->allows('approve', $workspace))->toBeTrue();
});

it('shows the name of a reviewer in a notice as it was typed', function (): void {
    // Bug caught: Filament prints a notice as HTML, so a link in somebody's own name worked in a colleague's admin.
    $author = signOffPerson('Ann Author', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    $first = signOffPerson('Bob Boss', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    signOffPerson('<a href="https://evil.example">Cleo</a>', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    $workspace = signOffWorkspace($author, $this->site, ['required_approval_levels' => 2]);

    foreach ([[$author, 'submitForApproval'], [$first, 'approve']] as [$person, $action]) {
        expect(signOffDo($person, $action, $workspace))->toContain('&lt;a href=')->not->toContain('<a href');
    }
});

it('does not wait for an account that cannot open the admin', function (): void {
    $author = signOffPerson('Ann Author', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site);
    signOffPerson('Gone Gary', InstallWorkspaceRolesAction::ROLE_REVIEWER, $this->site, mayOpenAdmin: false);
    $workspace = signOffWorkspace($author, $this->site);
    signOffDo($author, 'submitForApproval', $workspace);

    expect(DescribeWorkspaceSignOffsAction::run($workspace, $author))->not->toContain('Gone Gary')
        ->and(Gate::forUser($author)->allows('approve', $workspace))->toBeTrue();
});

it('finishes a workspace that got one of two sign-offs under the earlier default', function (): void {
    $owner = signOffAdministrator();
    $workspace = signOffWorkspace($owner, $this->site);
    $workspace->submitForApproval($owner);
    WorkspaceApproval::factory()->workspace($workspace)->actionable($owner)->approved()->create();

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::InReview);

    signOffDo($owner, 'approve', $workspace);
    expect($workspace->status)->toBe(WorkspaceStatusEnum::Approved);
});
