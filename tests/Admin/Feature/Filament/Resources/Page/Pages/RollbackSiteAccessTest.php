<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\RollbackPublishingReleaseAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\Pages\Pages\PageVersionHistoryPage;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\RollbackAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\Tests\Fixtures\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->shop = Site::factory()->createOne(['name' => 'Shop']);
    $this->blog = Site::factory()->createOne(['name' => 'Blog']);
    $this->shopPage = Page::factory()->withTranslations()->createOne(['name' => 'Shop page', 'site_id' => $this->shop->id]);
    $this->blogPage = Page::factory()->withTranslations()->createOne(['name' => 'Blog page', 'site_id' => $this->blog->id]);

    foreach ([$this->shopPage, $this->blogPage] as $page) {
        PageUrl::factory()->page($page)->site($page->site)->language($page->site->language)->createOne(['url' => '/a-page']);
    }
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

/** Publishes a changed copy of a record, as somebody's release does. */
function releaseWithChanged(Model $record, string $column, int|string $value): Version
{
    $workspace = Workspace::factory()->approved()->create();
    (new CopyOnWriteAction)->cloneForEdit(liveCopyOnItsSite($record)->fill([$column => $value]), $workspace);

    return (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true)->refresh();
}

function liveCopyOnItsSite(Model $record): Model
{
    $uuid = $record->getAttributes()['uuid'] ?? null;

    return $record::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereNull('deleted_at')
        ->where(...($uuid === null ? ['id', $record->getKey()] : ['uuid', $uuid]))
        ->firstOrFail();
}

/**
 * @param  list<Site>  $mayRollBack  the first is the one they are working on
 * @param  list<Site>  $mayOnlyEdit
 */
function signInAsSomebodyOn(array $mayRollBack, array $mayOnlyEdit = []): User
{
    $rights = ['ViewAny:Page', 'View:Page', 'Update:Page', 'ViewAny:Workspace', 'View:Workspace'];
    $person = User::factory()->createOne();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);

    foreach (['releases' => [$mayRollBack, [...$rights, PublishingStudioPermission::RollbackWorkspace->value]], 'edits' => [$mayOnlyEdit, $rights]] as $name => [$sites, $permissions]) {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $role = Role::findOrCreate($name, 'web')->givePermissionTo($permissions);

        foreach ($sites as $site) {
            $person->assignRoleForSite($site, $role);
        }
    }

    resolve(PermissionRegistrar::class)->setPermissionsTeamId($mayRollBack[0]->id);
    test()->actingAs($person);

    return $person;
}

/** @return array<array-key, mixed> */
function whatVisitorsSee(): array
{
    return [Version::query()->orderBy('id')->pluck('is_live', 'id')->all(), ...array_map(
        static fn (string $class): array => $class::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereNull('deleted_at')->orderBy('id')->get()->toArray(),
        [Page::class, Translation::class, PageUrl::class, Layout::class, Media::class],
    )];
}

function versionsOfPage(Page $page, Version $release): Testable
{
    $revision = PublishingRevision::query()->where('revisionable_uuid', $page->uuid)->where('version_id', $release->id)->sole();

    return livewire(PageVersionHistoryPage::class, ['record' => liveCopyOnItsSite($page)->getRouteKey()])->call('selectRevision', $revision->id);
}

it('rolls back only for somebody who may do so on every site that changes', function (Closure $changeOnBlog): void {
    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    $changeOnBlog($this->blogPage);
    releaseWithChanged($this->shopPage, 'name', 'Shop second');
    $before = whatVisitorsSee();
    expect((new Rollback)->sitesChangedBy($first)->sites()->pluck('name')->all())->toBe(['Blog', 'Shop']);

    foreach ([[[$this->shop], []], [[$this->shop], [$this->blog]]] as [$mayRollBack, $mayOnlyEdit]) {
        $person = signInAsSomebodyOn($mayRollBack, $mayOnlyEdit);

        expect(fn (): Version => (new Rollback)->rollbackTo($first, $person))->toThrow(AuthorizationException::class)
            ->and(whatVisitorsSee())->toEqual($before);
    }

    (new Rollback)->rollbackTo($first->refresh(), signInAsSomebodyOn([$this->shop, $this->blog]));

    expect(liveCopyOnItsSite($this->shopPage)->getAttribute('name'))->toBe('Shop first');
})->with([
    'a page a later release changed' => [fn (Page $page): Version => releaseWithChanged($page, 'name', 'Blog later')],
    'words a later release changed' => [fn (Page $page): Version => releaseWithChanged($page->translations()->firstOrFail(), 'title', 'Blog later')],
    'a layout of the other site' => [function (Page $page): void {
        $page->layout()->firstOrFail()->update(['site_id' => $page->site_id]);
        releaseWithChanged($page->layout()->firstOrFail(), 'name', 'Blog later');
    }],
    'a layout that every site can use' => [function (Page $page): void {
        $page->layout()->firstOrFail()->update(['site_id' => null]);
        releaseWithChanged($page->layout()->firstOrFail(), 'name', 'Shared later');
    }],
    'a picture a later release added' => [function (Page $page): void {
        $workspace = Workspace::factory()->approved()->createOne();
        Media::factory()->createOne(['model_type' => $page->getMorphClass(), 'model_id' => $page->id])->forceFill(['workspace_id' => $workspace->id])->saveQuietly();
        (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
    }],
    'a page somebody deleted since' => [fn (Page $page): ?bool => $page->delete()],
    'an address somebody deleted since' => [fn (Page $page): ?bool => $page->pageUrls()->firstOrFail()->delete()],
]);

it('asks about the site that a layout leaves', function (): void {
    $layout = $this->blogPage->layout()->firstOrFail();
    $layout->update(['site_id' => $this->shop->id]);

    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    releaseWithChanged($layout, 'site_id', $this->blog->id);
    $before = whatVisitorsSee();

    expect(fn (): Version => (new Rollback)->rollbackTo($first, signInAsSomebodyOn([$this->shop])))->toThrow(AuthorizationException::class)
        ->and(whatVisitorsSee())->toEqual($before);
});

it('lets an account that covers every site roll back', function (string $role, bool $rolesForEachSite): void {
    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    releaseWithChanged($this->blogPage, 'name', 'Blog later');
    $onShop = signInAsSomebodyOn([$this->shop]);
    $everywhere = User::factory()->createOne();
    Role::findOrCreate($role, 'web');
    $everywhere->assignGlobalRole($role);
    config(['permission.teams' => $rolesForEachSite]);
    resolve(PermissionRegistrar::class)->teams = $rolesForEachSite;

    expect(fn (): Version => (new Rollback)->rollbackTo($first, $onShop))->toThrow(AuthorizationException::class);
    (new Rollback)->rollbackTo($first->refresh(), $everywhere);
    expect(liveCopyOnItsSite($this->blogPage)->getAttribute('name'))->toBe('Blog page');
})->with([
    'a global administrator, roles kept for each site' => ['super_admin', true],
    'a role on every site, roles without a site' => ['releases', false],
]);

it('says nothing about sites where there is only one', function (): void {
    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    releaseWithChanged($this->shopPage, 'name', 'Shop second');
    $changed = (new Rollback)->sitesChangedBy($first);

    expect(RollbackPublishingReleaseAction::siteNotice($changed))->toBe('Sites that change: Shop.');
    Site::query()->whereKey($this->blog->id)->update(['deleted_at' => now()]);
    expect(RollbackPublishingReleaseAction::siteNotice($changed))->toBeNull();
});

it('counts words that no longer exist and that going forward again writes back', function (): void {
    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    $second = releaseWithChanged($this->blogPage->translations()->firstOrFail(), 'title', 'Blog later');
    (new Rollback)->rollbackTo($first);

    expect((new Rollback)->sitesChangedBy($second->refresh())->sites()->pluck('name')->all())->toBe(['Blog'])
        ->and(fn (): Version => (new Rollback)->rollbackTo($second, signInAsSomebodyOn([$this->shop])))->toThrow(AuthorizationException::class);
});

it('lets somebody roll back their own site after another one published before that, or saved a page directly', function (): void {
    releaseWithChanged($this->blogPage, 'name', 'Blog earlier');
    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    releaseWithChanged($this->shopPage, 'name', 'Shop second');
    $saved = Page::factory()->withTranslations()->createOne(['name' => 'Saved on the live site', 'site_id' => $this->blog->id]);

    signInAsSomebodyOn([$this->shop]);
    versionsOfPage($this->shopPage, $first)
        ->assertActionVisible('rollbackRelease')
        ->mountAction('rollbackRelease')
        ->assertMountedActionModalDontSee('Sites that change')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(liveCopyOnItsSite($this->shopPage)->getAttribute('name'))->toBe('Shop first')
        ->and(liveCopyOnItsSite($this->blogPage)->getAttribute('name'))->toBe('Blog earlier')
        ->and(liveCopyOnItsSite($saved)->getAttribute('name'))->toBe('Saved on the live site');
});

it('hides the button from somebody who may not, and says why without naming the other site', function (): void {
    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    releaseWithChanged($this->blogPage, 'name', 'Blog later');
    $before = whatVisitorsSee();

    signInAsSomebodyOn([$this->shop]);
    versionsOfPage($this->shopPage, $first)
        ->assertSee('Rolling back would change sites where you may not roll back.')
        ->assertDontSee('Blog')
        ->assertDontSee(__('capell-publishing-studio::workspace.revisions.rollback_release_action'))
        ->call('mountAction', 'rollbackRelease')
        ->call('callMountedAction')
        ->assertActionNotMounted('rollbackRelease');

    expect(whatVisitorsSee())->toEqual($before);
});

it('hides the undo of a first release that put pages of two sites live', function (): void {
    $workspace = Workspace::factory()->approved()->createOne();

    foreach ([$this->shopPage, $this->blogPage] as $page) {
        (new CopyOnWriteAction)->cloneForEdit(liveCopyOnItsSite($page)->fill(['name' => 'Together']), $workspace);
    }

    $release = (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true)->refresh();
    $before = whatVisitorsSee();

    signInAsSomebodyOn([$this->shop]);
    versionsOfPage($this->shopPage, $release)
        ->assertSee('Rolling back would change sites where you may not roll back.')
        ->assertDontSee(__('capell-publishing-studio::workspace.revisions.undo_release_action'))
        ->call('mountAction', 'undoRelease')
        ->call('callMountedAction')
        ->assertActionNotMounted('undoRelease');
    expect(whatVisitorsSee())->toEqual($before);

    signInAsSomebodyOn([$this->shop, $this->blog]);
    versionsOfPage($this->shopPage, $release)
        ->mountAction('undoRelease')
        ->assertMountedActionModalSee('Sites that change: Blog, Shop.')
        ->callMountedAction()
        ->assertHasNoActionErrors();
    expect(liveCopyOnItsSite($this->blogPage)->getAttribute('name'))->toBe('Blog page');
});

it('names the other sites before somebody rolls back', function (): void {
    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    releaseWithChanged($this->blogPage, 'name', 'Blog later');

    signInAsSomebodyOn([$this->shop, $this->blog]);
    versionsOfPage($this->shopPage, $first)
        ->mountAction('rollbackRelease')
        ->assertMountedActionModalSee('Sites that change: Blog.')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(liveCopyOnItsSite($this->blogPage)->getAttribute('name'))->toBe('Blog page');
});

it('says so when something changes that every site can use', function (): void {
    $layout = $this->blogPage->layout()->firstOrFail();
    $layout->update(['site_id' => null, 'name' => 'Shared']);

    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    releaseWithChanged($layout, 'name', 'Shared later');

    signInAsSomebodyOn([$this->shop, $this->blog]);
    versionsOfPage($this->shopPage, $first)->mountAction('rollbackRelease')->assertMountedActionModalSee('Every site can change, because something they share changes too, such as a layout.');
});

it('gives the same answer in the list of workspaces', function (): void {
    releaseWithChanged($this->shopPage, 'name', 'Shop first');
    $second = releaseWithChanged($this->shopPage, 'name', 'Shop second');
    releaseWithChanged($this->blogPage, 'name', 'Blog later');
    $before = whatVisitorsSee();
    // The list shows open workspaces only, but an application can list the published ones with the same buttons.
    $workspace = Workspace::query()->findOrFail($second->source_workspace_id);
    $rollBack = TestAction::make(RollbackAction::class)->table($workspace);

    $workspace->forceFill(['status' => WorkspaceStatusEnum::Approved, 'created_by' => signInAsSomebodyOn([$this->shop])->id])->save();
    livewire(ManagePublishingStudio::class)
        ->mountAction($rollBack)
        ->assertMountedActionModalSee('Rolling back would change sites where you may not roll back.')
        ->assertMountedActionModalDontSee(['Blog', __('capell-admin::workspace.rollback.reason'), __('filament-actions::modal.actions.confirm.label')])
        ->callMountedAction()
        ->assertNotified(__('capell-admin::workspace.notifications.rollback_failed'));
    expect(whatVisitorsSee())->toEqual($before);

    $workspace->forceFill(['created_by' => signInAsSomebodyOn([$this->shop, $this->blog])->id])->save();
    livewire(ManagePublishingStudio::class)
        ->mountAction($rollBack)
        ->assertMountedActionModalSee(['Sites that change: Blog, Shop.', __('capell-admin::workspace.rollback.reason')])
        ->fillForm(['reason' => 'Mistake'])
        ->callMountedAction()
        ->assertNotified(__('capell-admin::workspace.notifications.rolled_back'));
    expect(liveCopyOnItsSite($this->shopPage)->getAttribute('name'))->toBe('Shop first')
        ->and(liveCopyOnItsSite($this->blogPage)->getAttribute('name'))->toBe('Blog page');
});

it('leaves a release alone that went live while the window was open, and says so', function (): void {
    $first = releaseWithChanged($this->shopPage, 'name', 'Shop first');
    $second = releaseWithChanged($this->shopPage, 'name', 'Shop second');
    $person = signInAsSomebodyOn([$this->shop, $this->blog]);
    $workspace = Workspace::query()->findOrFail($second->source_workspace_id);
    $workspace->forceFill(['status' => WorkspaceStatusEnum::Approved, 'created_by' => $person->id])->save();

    $history = versionsOfPage($this->shopPage, $first)->mountAction('rollbackRelease');
    $list = livewire(ManagePublishingStudio::class)->mountAction(TestAction::make(RollbackAction::class)->table($workspace));
    releaseWithChanged($this->blogPage, 'name', 'Blog published meanwhile');
    $before = whatVisitorsSee();

    $history->callMountedAction()->assertNotified(
        Notification::make()->danger()->title('The release could not be rolled back.')
            ->body('Nothing was rolled back. Another release went live while this window was open. Open it again to see what would change now.'),
    );
    $list->fillForm(['reason' => 'Mistake'])->callMountedAction()->assertNotified(__('capell-admin::workspace.notifications.rollback_failed'));
    expect(whatVisitorsSee())->toEqual($before);

    versionsOfPage($this->shopPage, $first)->callAction('rollbackRelease')->assertNotified('The entire release was rolled back.');
    expect(liveCopyOnItsSite($this->shopPage)->getAttribute('name'))->toBe('Shop first');
});
