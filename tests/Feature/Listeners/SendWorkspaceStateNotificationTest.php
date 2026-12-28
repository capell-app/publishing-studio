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

beforeEach(function (): void {
    InstallWorkspaceRolesAction::run();
});

it('sends no workspace notifications while Publishing Studio is disabled, and resumes once re-enabled', function (): void {
    Notification::fake();
    $actor = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole(InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $event = new WorkspaceStateChanged(
        Workspace::factory()->open()->create(),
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
    $actor->assignRole(InstallWorkspaceRolesAction::ROLE_EDITOR);

    $reviewer = User::factory()->create();
    $reviewer->assignRole(InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $releaseManager = User::factory()->create();
    $releaseManager->assignRole(InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER);

    $workspace = Workspace::factory()->open()->create();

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
    $reviewer->assignRole(InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $workspace = Workspace::factory()->open()->create();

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
    $multiRole->assignRole(InstallWorkspaceRolesAction::ROLE_REVIEWER);
    $multiRole->assignRole(InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER);

    $workspace = Workspace::factory()->open()->create();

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
    $editor->assignRole(InstallWorkspaceRolesAction::ROLE_EDITOR);

    $reviewer = User::factory()->create();
    $reviewer->assignRole(InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $releaseManager = User::factory()->create();
    $releaseManager->assignRole(InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER);

    $workspace = Workspace::factory()->create(['status' => WorkspaceStatusEnum::Published]);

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
    $editor->assignRole(InstallWorkspaceRolesAction::ROLE_EDITOR);

    $reviewer = User::factory()->create();
    $reviewer->assignRole(InstallWorkspaceRolesAction::ROLE_REVIEWER);

    $workspace = Workspace::factory()->open()->create();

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

    $workspace = Workspace::factory()->open()->create();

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
