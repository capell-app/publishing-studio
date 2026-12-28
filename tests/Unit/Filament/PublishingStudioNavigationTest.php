<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\DryRunReport;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Filament\Pages\StaleDraftsPage;
use Capell\PublishingStudio\Filament\Resources\PreviewLinks\PreviewLinkResource;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\CompareAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\PublishAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\RollbackAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\ValidateAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Notifications\WorkspaceStateNotification;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Tests\Fixtures\ReadinessPublisher;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\FilamentNotificationTestSupport;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

it('moves publishing workflow utilities out of content navigation', function (): void {
    expect(WorkspaceResource::getNavigationGroup())->toBeNull()
        ->and(ScheduledPublishingPage::getNavigationGroup())->toBeNull()
        ->and(ScheduledPublishingPage::getNavigationItems()[0]->getSort())->toBe(1)
        ->and(StaleDraftsPage::getNavigationGroup())->toBeNull()
        ->and(StaleDraftsPage::getNavigationItems()[0]->getSort())->toBe(2)
        ->and(PreviewLinkResource::getNavigationGroup())->toBeNull()
        ->and(PreviewLinkResource::getNavigationItems()[0]->getSort())->toBe(3);
});

it('links workspace state emails to the registered workspace list', function (): void {
    $mail = new WorkspaceStateNotification(Workspace::factory()->create(), 'approved')->toMail(new stdClass);

    expect($mail->actionUrl)->toBe(WorkspaceResource::getUrl('index', panel: 'admin'));
});

it('links the compare action to the registered workspace compare page', function (): void {
    Gate::before(static fn (User $user): bool => true);
    test()->actingAs(User::factory()->create());

    $workspace = Workspace::factory()->create();
    $action = CompareAction::make()->record($workspace);

    expect($action->getUrl())
        ->toBe(WorkspaceResource::getUrl('compare', ['record' => $workspace]));
});

it('builds publish and rollback action surfaces from workspace state', function (): void {
    Gate::before(static fn (User $user): bool => true);
    test()->actingAs(User::factory()->create());

    $approvedWorkspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Approved,
    ]);
    $draftWorkspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open,
    ]);

    $latestNumber = Version::query()->max('number') ?? 0;
    throw_unless(is_int($latestNumber), RuntimeException::class, 'Version numbers must be integers.');
    $previousVersion = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => $latestNumber + 1,
        'name' => 'Previous live version',
        'is_live' => false,
        'manifest' => [],
        'published_at' => now()->subDay(),
    ]);
    $publishedVersion = Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => $previousVersion->number + 1,
        'name' => 'Published workspace version',
        'is_live' => false,
        'manifest' => [],
        'source_workspace_id' => $approvedWorkspace->getKey(),
        'published_at' => now(),
    ]);

    $publishAction = PublishAction::make('publish')
        ->record($approvedWorkspace);
    $rollbackAction = RollbackAction::make('rollback')
        ->record($approvedWorkspace);

    expect(PublishAction::getDefaultName())->toBe('publish')
        ->and(RollbackAction::getDefaultName())->toBe('rollback')
        ->and($publishAction->isVisible())->toBeTrue()
        ->and(PublishAction::make('publish')->record($draftWorkspace)->isVisible())->toBeFalse()
        ->and($publishAction->getModalDescription())->toBeString()
        ->and($publishAction->getSchema(Schema::make()))->toBeNull()
        ->and($rollbackAction->isVisible())->toBeTrue()
        ->and($rollbackAction->getModalHeading())->toBeString()
        ->and($rollbackAction->getModalDescription())->toBeString()
        ->and($rollbackAction->getSchema(Schema::make())?->getComponents()[0] ?? null)->toBeInstanceOf(Textarea::class)
        ->and(RollbackAction::make('rollback')->record(Workspace::factory()->create())->isVisible())->toBeFalse()
        ->and($publishedVersion->exists)->toBeTrue();
});

it('reports validation action outcomes for failures warnings and clean dry runs', function (): void {
    $workspace = Workspace::factory()->create();
    $action = ValidateAction::make('validate');
    $failureReport = new DryRunReport($workspace, false, null, [], [], new RuntimeException('Validation failed'));
    $warningReport = new DryRunReport($workspace, false, null, [
        ['site_id' => 1, 'language_id' => 1, 'url' => '/conflict'],
    ], [Workspace::class => 2]);
    $cleanReport = new DryRunReport($workspace, true, null, [], [Workspace::class => 3]);

    foreach ([
        [$failureReport, 'danger', 'validate_failed'],
        [$warningReport, 'warning', 'validate_warnings'],
        [$cleanReport, 'success', 'validate_passed'],
    ] as [$report, $status, $title]) {
        app()->instance(Publisher::class, new ReadinessPublisher($report));
        publishingStudioInvokeWorkspaceAction($action, $workspace);
        $notifications = FilamentNotificationTestSupport::pull();
        expect($notifications)->toHaveCount(1)
            ->and(data_get($notifications[0], 'status'))->toBe($status)
            ->and(data_get($notifications[0], 'title'))->toBe(__('capell-admin::workspace.notifications.' . $title));
    }
});

it('handles publish action release window and blocked report branches from workspace state', function (): void {
    Gate::before(static fn (User $user): bool => true);

    test()->actingAs(User::factory()->create());
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-30 12:00:00', 'UTC'));
    config()->set('capell.publishing-studio.release_windows.enabled', true);
    config()->set('capell.publishing-studio.release_windows.timezone', 'UTC');
    config()->set('capell.publishing-studio.release_windows.windows', [
        ['days' => ['mon'], 'start' => '09:00', 'end' => '10:00'],
    ]);

    $workspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Approved,
    ]);

    $windowSchema = PublishAction::make('publish')
        ->record($workspace)
        ->getSchema(Schema::make());

    $site = Site::factory()->create();
    $language = Language::factory()->create();
    foreach ([0 => 1, $workspace->id => 2] as $workspaceId => $pageId) {
        DB::table('page_urls')->insert([
            'workspace_id' => $workspaceId, 'site_id' => $site->id, 'language_id' => $language->id,
            'url' => '/duplicate', 'pageable_type' => 'page', 'pageable_id' => $pageId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $blockedAction = PublishAction::make('publish')->record($workspace);

    publishingStudioInvokeWorkspaceAction($blockedAction, $workspace);
    Notification::assertNotified(__('capell-admin::workspace.notifications.publish_blocked'));

    Auth::logout();

    $noUserAction = PublishAction::make('publish')
        ->record($workspace);

    publishingStudioInvokeWorkspaceAction($noUserAction, $workspace);

    expect($windowSchema?->getComponents()[0] ?? null)->toBeInstanceOf(Checkbox::class)
        ->and($blockedAction->getModalDescription())->toBeString()
        ->and($workspace->fresh()->status)->toBe(WorkspaceStatusEnum::Approved);

    CarbonImmutable::setTestNow();
});

function publishingStudioReleaseGoesLive(string $name): Version
{
    Version::query()->update(['is_live' => false]);

    $latestNumber = Version::query()->max('number') ?? 0;
    throw_unless(is_int($latestNumber), RuntimeException::class, 'Version numbers must be integers.');

    return Version::query()->create([
        'uuid' => (string) Str::uuid(),
        'number' => $latestNumber + 1,
        'name' => $name,
        'is_live' => true,
        'manifest' => [],
        'published_at' => now(),
    ]);
}

it('publishes a draft that was started before another release went live', function (): void {
    Gate::before(static fn (User $user): bool => true);

    test()->actingAs(User::factory()->create());
    config()->set('capell.publishing-studio.release_windows.enabled', false);

    $currentVersion = publishingStudioReleaseGoesLive('Current live version');
    $workspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Approved,
        'base_version_id' => max(0, $currentVersion->id - 1),
    ]);

    publishingStudioInvokeWorkspaceAction(PublishAction::make('publish')->record($workspace), $workspace);
    Notification::assertNotified(__('capell-admin::workspace.notifications.published'));

    expect($workspace->fresh()->status)->toBe(WorkspaceStatusEnum::Published);
});

it('reports a publish that another release overtook without mutating the approved workspace', function (): void {
    Gate::before(static fn (User $user): bool => true);

    test()->actingAs(User::factory()->create());
    config()->set('capell.publishing-studio.release_windows.enabled', false);

    $workspace = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Approved,
        'base_version_id' => publishingStudioReleaseGoesLive('Current live version')->id,
    ]);

    // The publisher reads the live version, then opens its transaction and locks it.
    Event::listen(TransactionBeginning::class, static function (): void {
        if (Version::query()->where('name', 'Overtaking release')->doesntExist()) {
            publishingStudioReleaseGoesLive('Overtaking release');
        }
    });

    publishingStudioInvokeWorkspaceAction(PublishAction::make('publish')->record($workspace), $workspace);
    Notification::assertNotified(__('capell-admin::workspace.notifications.publish_failed'));

    expect($workspace->fresh()->status)->toBe(WorkspaceStatusEnum::Approved)
        ->and(Version::query()->where('source_workspace_id', $workspace->id)->exists())->toBeFalse();
});

/**
 * @param  array<string, mixed>  $data
 */
function publishingStudioInvokeWorkspaceAction(Action $action, Workspace $workspace, array $data = []): void
{
    $closure = $action->getActionFunction();

    expect($closure)->not->toBeNull();

    $action->evaluate(
        $closure,
        [
            'record' => $workspace,
            'data' => $data,
        ],
        [
            Action::class => $action,
            Workspace::class => $workspace,
        ],
    );
}
