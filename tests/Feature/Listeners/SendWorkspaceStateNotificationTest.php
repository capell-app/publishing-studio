<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\InstallWorkspaceRolesAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Enums\WorkspaceTransitionEnum;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Listeners\SendWorkspaceStateNotification;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\WorkspaceStateNotification;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\Publisher;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    InstallWorkspaceRolesAction::run();
    $this->site = Site::factory()->create();
});

function holdsWorkspaceRole(User $person, Site $site, string $role): void
{
    resolve(UserAccess::class)->assignOnSite($person, $site, Role::findByName($role));
}

/** A workspace with a page of this site in it. */
function workspaceOnSite(Site $site, WorkspaceStatusEnum $status = WorkspaceStatusEnum::Open): Workspace
{
    $workspace = Workspace::factory()->create(['status' => $status]);
    Page::factory()->site($site)->createOne(['workspace_id' => $workspace->getKey()]);

    return $workspace;
}

it('sends no workspace notifications while Publishing Studio is disabled, and resumes once re-enabled', function (): void {
    Notification::fake();
    $actor = User::factory()->create();
    $reviewer = User::factory()->create();
    holdsWorkspaceRole($reviewer, $this->site, InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $event = new WorkspaceStateChanged(
        workspaceOnSite($this->site),
        WorkspaceStatusEnum::Open,
        WorkspaceStatusEnum::InReview,
        WorkspaceTransitionEnum::Submitted->value,
        $actor,
        'Please review',
    );

    CapellCore::markPackageDisabled(PublishingStudioServiceProvider::$packageName);
    (new SendWorkspaceStateNotification)->handle($event);

    Notification::assertNothingSent();

    CapellCore::markPackageInstalled(PublishingStudioServiceProvider::$packageName);
    (new SendWorkspaceStateNotification)->handle($event);

    Notification::assertSentTo($reviewer, WorkspaceStateNotification::class);
});

it('notifies reviewer and release manager on Submitted transition, excluding the actor', function (): void {
    Notification::fake();

    $actor = User::factory()->create();
    holdsWorkspaceRole($actor, $this->site, InstallWorkspaceRolesAction::ROLE_EDITOR);

    $reviewer = User::factory()->create();
    holdsWorkspaceRole($reviewer, $this->site, InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $releaseManager = User::factory()->create();
    holdsWorkspaceRole($releaseManager, $this->site, InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER);

    $workspace = workspaceOnSite($this->site);

    (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged(
        $workspace,
        WorkspaceStatusEnum::Open,
        WorkspaceStatusEnum::InReview,
        WorkspaceTransitionEnum::Submitted->value,
        $actor,
        'Please review',
    ));

    Notification::assertSentTo($reviewer, WorkspaceStateNotification::class);
    Notification::assertSentTo($releaseManager, WorkspaceStateNotification::class);
    Notification::assertNotSentTo($actor, WorkspaceStateNotification::class);
});

it('does nothing when notifications are disabled via config', function (): void {
    Notification::fake();

    config()->set('capell.publishing-studio.notifications.enabled', false);

    $reviewer = User::factory()->create();
    holdsWorkspaceRole($reviewer, $this->site, InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $workspace = workspaceOnSite($this->site);

    (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged(
        $workspace,
        WorkspaceStatusEnum::Open,
        WorkspaceStatusEnum::InReview,
        WorkspaceTransitionEnum::Submitted->value,
    ));

    Notification::assertNothingSent();
});

it('deduplicates users who carry more than one recipient role', function (): void {
    Notification::fake();

    $multiRole = User::factory()->create();
    holdsWorkspaceRole($multiRole, $this->site, InstallWorkspaceRolesAction::ROLE_REVIEWER);
    holdsWorkspaceRole($multiRole, $this->site, InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER);

    $workspace = workspaceOnSite($this->site);

    (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged(
        $workspace,
        WorkspaceStatusEnum::Open,
        WorkspaceStatusEnum::InReview,
        WorkspaceTransitionEnum::Submitted->value,
    ));

    Notification::assertSentToTimes($multiRole, WorkspaceStateNotification::class, 1);
});

it('routes Published transition to editors, reviewers and release managers', function (): void {
    Notification::fake();

    $editor = User::factory()->create();
    holdsWorkspaceRole($editor, $this->site, InstallWorkspaceRolesAction::ROLE_EDITOR);

    $reviewer = User::factory()->create();
    holdsWorkspaceRole($reviewer, $this->site, InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $releaseManager = User::factory()->create();
    holdsWorkspaceRole($releaseManager, $this->site, InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER);

    $workspace = workspaceOnSite($this->site, WorkspaceStatusEnum::Published);

    (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged(
        $workspace,
        WorkspaceStatusEnum::Approved,
        WorkspaceStatusEnum::Published,
        WorkspaceTransitionEnum::Published->value,
    ));

    Notification::assertSentTo($editor, WorkspaceStateNotification::class);
    Notification::assertSentTo($reviewer, WorkspaceStateNotification::class);
    Notification::assertSentTo($releaseManager, WorkspaceStateNotification::class);
});

it('routes Rejected transition only to editors', function (): void {
    Notification::fake();

    $editor = User::factory()->create();
    holdsWorkspaceRole($editor, $this->site, InstallWorkspaceRolesAction::ROLE_EDITOR);

    $reviewer = User::factory()->create();
    holdsWorkspaceRole($reviewer, $this->site, InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $workspace = workspaceOnSite($this->site);

    (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged(
        $workspace,
        WorkspaceStatusEnum::InReview,
        WorkspaceStatusEnum::Open,
        WorkspaceTransitionEnum::Rejected->value,
    ));

    Notification::assertSentTo($editor, WorkspaceStateNotification::class);
    Notification::assertNotSentTo($reviewer, WorkspaceStateNotification::class);
});

it('sends nothing when the transition has no recipient roles configured', function (): void {
    Notification::fake();

    $workspace = workspaceOnSite($this->site);

    (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged(
        $workspace,
        WorkspaceStatusEnum::Open,
        WorkspaceStatusEnum::Abandoned,
        WorkspaceTransitionEnum::Abandoned->value,
    ));

    Notification::assertNothingSent();
});

it('renders a Submitted mail with an action-required subject and Review & Approve CTA', function (): void {
    $actor = User::factory()->create(['name' => 'Ada']);
    $reviewer = User::factory()->create();

    $workspace = Workspace::factory()->open()->create(['name' => 'Release April']);

    $notification = new WorkspaceStateNotification(
        $workspace,
        WorkspaceTransitionEnum::Submitted->value,
        $actor,
        'Please review by EOD',
    );

    $mail = $notification->toMail($reviewer);

    expect($mail->subject)->toContain('Action required')
        ->and($mail->subject)->toContain('Release April')
        ->and($mail->actionText)->toBe('Review & Approve')
        ->and($mail->level)->toBe('warning')
        ->and(implode(' ', $mail->introLines))
        ->toContain('Ada')
        ->and(implode(' ', $mail->introLines))
        ->toContain('submitted workspace')
        ->and(implode(' ', $mail->introLines))
        ->toContain('Please review by EOD');
});

it('renders non-submitted transitions with their transition-specific CTA', function (): void {
    $reviewer = User::factory()->create();
    $workspace = Workspace::factory()->approved()->create(['name' => 'Q2 Launch']);

    $approved = new WorkspaceStateNotification(
        $workspace,
        WorkspaceTransitionEnum::Approved->value,
    )->toMail($reviewer);

    $rejected = new WorkspaceStateNotification(
        $workspace,
        WorkspaceTransitionEnum::Rejected->value,
    )->toMail($reviewer);

    $published = new WorkspaceStateNotification(
        $workspace,
        WorkspaceTransitionEnum::Published->value,
    )->toMail($reviewer);

    expect($approved->actionText)->toBe('Publish workspace')
        ->and($rejected->actionText)->toBe('Edit workspace')
        ->and($published->actionText)->toBe('View on live');
});

it("tells the people who hold Capell roles inside an application's own panel, and never by the application's roles", function (): void {
    $actor = User::factory()->create();
    $hostReviewer = User::factory()->create();
    $hostReviewer->assignRole(InstallWorkspaceRolesAction::ROLE_REVIEWER);
    config(['capell.install.mode' => 'embedded']);
    [$author, $editor, $administrator] = User::factory()->count(3)->create();
    resolve(UserAccess::class)->assignGlobally($author, 'author');
    resolve(UserAccess::class)->assignGlobally($editor, 'editor');
    resolve(UserAccess::class)->assignGlobally($administrator, 'administrator');
    resolve(UserAccess::class)->assignGlobally($actor, 'editor');

    $workspace = Workspace::factory()->open()->create();
    Page::factory()->createOne(['workspace_id' => $workspace->getKey()]);
    $tell = static function (WorkspaceTransitionEnum $transition) use ($workspace, $actor): void {
        Notification::fake();
        (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged($workspace, WorkspaceStatusEnum::Open, WorkspaceStatusEnum::InReview, $transition->value, $actor));
    };

    $tell(WorkspaceTransitionEnum::Submitted);
    Notification::assertSentTo([$editor, $administrator], WorkspaceStateNotification::class);
    Notification::assertNotSentTo([$author, $actor, $hostReviewer], WorkspaceStateNotification::class);

    $tell(WorkspaceTransitionEnum::ChangesRequested);
    Notification::assertSentTo($author, WorkspaceStateNotification::class);
    Notification::assertNotSentTo([$editor, $administrator, $hostReviewer], WorkspaceStateNotification::class);
});

it("tells nobody in an application's own panel about a workspace of a site they do not work on", function (): void {
    config(['capell.install.mode' => 'embedded']);
    [$first, $second] = Site::factory()->count(2)->create()->all();
    $access = resolve(UserAccess::class);
    [$author, $editor, $elsewhere, $authorHere, $everywhere, $bystander] = User::factory()->count(6)->create();
    $access->assignOnSite($author, $first, 'author');
    $access->assignOnSite($editor, $first, 'editor');
    $access->assignOnSite($elsewhere, $second, 'editor');
    // An Editor there and an Author here does not review here.
    $access->assignOnSite($authorHere, $first, 'author');
    $access->assignOnSite($authorHere, $second, 'editor');
    $access->assignGlobally($everywhere, 'administrator');

    $tell = static function (Workspace $workspace) use ($author): void {
        Notification::fake();
        (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged($workspace, WorkspaceStatusEnum::Open, WorkspaceStatusEnum::InReview, WorkspaceTransitionEnum::Submitted->value, $author, 'A private note'));
    };

    $workspace = Workspace::factory()->open()->create();
    Page::factory()->site($first)->createOne(['workspace_id' => $workspace->getKey()]);
    $tell($workspace);
    Notification::assertSentTo([$editor, $everywhere], WorkspaceStateNotification::class);
    Notification::assertNotSentTo([$elsewhere, $authorHere, $author, $bystander], WorkspaceStateNotification::class);

    // With a page on the second site as well, it is for people with a role on every site.
    Page::factory()->site($second)->createOne(['workspace_id' => $workspace->getKey()]);
    $tell($workspace);
    Notification::assertSentTo($everywhere, WorkspaceStateNotification::class);
    Notification::assertNotSentTo([$editor, $elsewhere, $authorHere], WorkspaceStateNotification::class);
});

it("tells nobody in Capell's own admin about a workspace of a site they do not work on", function (WorkspaceTransitionEnum $transition, bool $pagesHaveLeft): void {
    Notification::fake();
    [$here, $elsewhere] = Site::factory()->count(2)->create()->all();
    [$reviewerHere, $reviewerElsewhere, $authorHere] = User::factory()->count(3)->create();
    holdsWorkspaceRole($reviewerHere, $here, InstallWorkspaceRolesAction::ROLE_REVIEWER);
    holdsWorkspaceRole($reviewerElsewhere, $elsewhere, InstallWorkspaceRolesAction::ROLE_REVIEWER);
    // Somebody who reviews there and only has another role here does not review here.
    holdsWorkspaceRole($authorHere, $elsewhere, InstallWorkspaceRolesAction::ROLE_REVIEWER);
    resolve(UserAccess::class)->assignOnSite($authorHere, $here, Role::findOrCreate('author'));

    $workspace = $pagesHaveLeft ? Workspace::factory()->open()->create() : workspaceOnSite($here);

    (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged(
        $workspace,
        WorkspaceStatusEnum::Open,
        WorkspaceStatusEnum::InReview,
        $transition->value,
        notes: 'A private note',
        siteIds: $pagesHaveLeft ? [(int) $here->getKey()] : null,
    ));

    Notification::assertSentTo($reviewerHere, WorkspaceStateNotification::class);
    Notification::assertNotSentTo([$reviewerElsewhere, $authorHere], WorkspaceStateNotification::class);
})->with([
    'sent for review' => [WorkspaceTransitionEnum::Submitted, false],
    'published' => [WorkspaceTransitionEnum::Published, true],
]);

it('tells only people who may open it about a workspace that has no page yet', function (): void {
    Notification::fake();
    [$maker, $reviewer] = User::factory()->count(2)->create();
    holdsWorkspaceRole($maker, $this->site, InstallWorkspaceRolesAction::ROLE_EDITOR);
    holdsWorkspaceRole($reviewer, $this->site, InstallWorkspaceRolesAction::ROLE_EDITOR);
    $workspace = Workspace::factory()->open()->create(['created_by' => $maker->getKey()]);

    (new SendWorkspaceStateNotification)->handle(new WorkspaceStateChanged(
        $workspace,
        WorkspaceStatusEnum::InReview,
        WorkspaceStatusEnum::Open,
        WorkspaceTransitionEnum::ChangesRequested->value,
        notes: 'A private note',
    ));

    Notification::assertSentTo($maker, WorkspaceStateNotification::class);
    Notification::assertNotSentTo($reviewer, WorkspaceStateNotification::class);
});

it('tells the people of the site when its pages are published, and nobody of another site', function (): void {
    config(['capell.install.mode' => 'embedded']);
    [$first, $second] = Site::factory()->count(2)->create()->all();
    $access = resolve(UserAccess::class);
    [$publisher, $editor, $author, $elsewhere, $everywhere, $bystander] = User::factory()->count(6)->create();
    $access->assignOnSite($publisher, $first, 'administrator');
    $access->assignOnSite($editor, $first, 'editor');
    $access->assignOnSite($author, $first, 'author');
    $access->assignOnSite($elsewhere, $second, 'editor');
    $access->assignGlobally($everywhere, 'administrator');

    $publish = static function (Site ...$sites) use ($publisher): void {
        $workspace = Workspace::factory()->approved()->create();

        foreach ($sites as $site) {
            Page::factory()->site($site)->createOne(['workspace_id' => $workspace->getKey()]);
        }

        Notification::fake();
        (new Publisher)->publish($workspace, $publisher, bypassWindow: true, bypassChecks: true);
        expect($workspace->pageSiteIds())->toBe([]);
    };

    $publish($first);
    Notification::assertSentToTimes($editor, WorkspaceStateNotification::class, 1);
    Notification::assertSentTo([$author, $everywhere], WorkspaceStateNotification::class);
    Notification::assertNotSentTo([$publisher, $elsewhere, $bystander], WorkspaceStateNotification::class);

    // With pages on both sites it is for people with a role on every site, as before it was published.
    $publish($first, $second);
    Notification::assertSentTo($everywhere, WorkspaceStateNotification::class);
    Notification::assertNotSentTo([$editor, $author, $elsewhere, $bystander], WorkspaceStateNotification::class);
});

it('shows a workspace name, a person and a review note in the mail as they were typed', function (): void {
    $author = User::factory()->create(['name' => 'Ada [Sales](https://example.test/person)']);
    $workspace = Workspace::factory()->open()->create(['name' => 'Draft: [2027] *Prices* [list](https://example.test/name)']);
    $mail = new WorkspaceStateNotification(
        $workspace,
        WorkspaceTransitionEnum::Submitted->value,
        $author,
        "See [the brief](https://example.test/note) & <b>reply</b>\n# today",
    )->toMail(new stdClass);

    $html = (string) $mail->render();
    $words = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) ?? '';

    expect($html)->not->toContain('href="https://example.test/')
        ->and($words)->toContain(
            'Ada [Sales](https://example.test/person)',
            'Draft: [2027] *Prices* [list](https://example.test/name)',
            'See [the brief](https://example.test/note) & <b>reply</b>',
            '# today',
        );
});
