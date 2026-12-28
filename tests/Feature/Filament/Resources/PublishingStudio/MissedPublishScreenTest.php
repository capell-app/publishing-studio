<?php

declare(strict_types=1);

use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\PublishingStudio\Tests\Fixtures\MissedPublishScreenCheck;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);
    Permission::findOrCreate(PublishingStudioPermission::PublishWorkspace->value);
    $this->actingAsAdmin();
    $admin = auth()->user();
    throw_unless($admin instanceof User, RuntimeException::class, 'Expected the Capell test user.');
    $admin->givePermissionTo(PublishingStudioPermission::PublishWorkspace->value);
});

function approvedWorkspaceWithAPage(): Workspace
{
    $workspace = Workspace::factory()->approved()->createOne(['name' => 'Spring programme']);
    Page::withoutEvents(fn (): Page => Page::factory()->createOne(['name' => 'Spring', 'workspace_id' => $workspace->id]));

    return $workspace;
}

it('refuses a schedule and a publish with what is wrong and a link to the page', function (string $action, array $data, string $title): void {
    config()->set('capell.publishing-studio.publish_checks', [MissedPublishScreenCheck::class]);
    $workspace = approvedWorkspaceWithAPage();

    Livewire::test(ManagePublishingStudio::class)
        ->callTableAction($action, $workspace, data: $data);

    $page = Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->firstOrFail();
    resolve(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();
    $shown = (string) json_encode($notifications->notifications->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Approved)
        ->and($shown)->toContain($title)
        ->and($shown)->toContain('A link goes &lt;b&gt;nowhere&lt;/b&gt;.')
        ->and($shown)->toContain('/pages/' . $page->id . '/edit')
        ->and($shown)->toContain('Open “Spring”');
})->with([
    'schedule' => ['schedule', ['publish_at' => '2099-01-05 09:00:00'], 'Not scheduled'],
    'publish' => ['publish', [], 'Not published'],
]);

it('says so when a workspace that is held back is published, and that articles have no place in one', function (): void {
    $workspace = approvedWorkspaceWithAPage();
    $workspace->update(['embargo_until' => CarbonImmutable::now()->addWeek()]);

    Livewire::test(ManagePublishingStudio::class)
        ->assertSee('Articles are published one by one')
        ->callTableAction('publish', $workspace)
        ->assertNotified(__('capell-admin::workspace.notifications.publish_failed'));

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Approved);
});

it('shows why a workspace did not go live, apart from the scheduled ones, and publishes it on Try again', function (): void {
    $workspace = approvedWorkspaceWithAPage();
    (new SchedulePublishAction)->schedule($workspace, CarbonImmutable::now()->addHour(), auth()->user());
    $waiting = Workspace::factory()->scheduled(CarbonImmutable::now()->addWeek())->createOne(['name' => 'Summer programme']);
    config()->set('capell.publishing-studio.publish_checks', [MissedPublishScreenCheck::class]);

    expect(Livewire::test(ListKitStatsWidget::class, ['resource' => WorkspaceResource::class])->html())->not->toContain('Did not go live');

    $this->travel(2)->hours();
    RunDueSchedulerEventsAction::run();
    Cache::flush();

    expect(Livewire::test(ListKitStatsWidget::class, ['resource' => WorkspaceResource::class])->html())->toContain('Did not go live');

    config()->set('capell.publishing-studio.publish_checks', []);

    Livewire::test(ManagePublishingStudio::class)
        ->assertSee('Did not go live')
        ->assertSee('A link goes <b>nowhere</b>.')
        ->assertTableActionHidden('retryMissedPublish', $waiting)
        ->filterTable('status', 'scheduled')
        ->assertCanSeeTableRecords([$waiting])
        ->assertCanNotSeeTableRecords([$workspace])
        ->filterTable('status', 'did_not_go_live')
        ->assertCanSeeTableRecords([$workspace])
        ->assertCanNotSeeTableRecords([$waiting])
        ->callTableAction('retryMissedPublish', $workspace)
        ->assertNotified('Workspace published.');

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published);
});
