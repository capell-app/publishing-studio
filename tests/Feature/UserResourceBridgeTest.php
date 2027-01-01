<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Bridges\UserResourceBridge;
use Capell\Admin\Data\Bridges\AdminBridgeContextData;
use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Widgets\Dashboard\MyWorkQueueFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\RecentlyPublishedFilamentWidget;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\Extensions\ExtensionPageRegistry;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\PublishingStudio\Bridges\PublishingStudioAdminBridge;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Extenders\PublishingStudioUserSchemaExtender;
use Capell\PublishingStudio\Filament\Pages\ActivityTrailPage;
use Capell\PublishingStudio\Filament\Pages\PublishingWorkflowPage;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Filament\Pages\StaleDraftsPage;
use Capell\PublishingStudio\Filament\Resources\PreviewLinks\PreviewLinkResource;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\PreviewLinksRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\VersionsRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\WorkspaceApprovalsRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\WorkspaceFieldCommentsRelationManager;
use Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\WorkspacesRelationManager;
use Capell\PublishingStudio\Filament\Settings\PublishingStudioSettingsSchema;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceActivityFilamentWidget;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Models\WorkspaceFieldComment;
use Capell\PublishingStudio\Providers\AdminServiceProvider;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\LegacyAdminBridgeFallbackHost;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Livewire;
use Spatie\LaravelSettings\Factories\SettingsRepositoryFactory;
use Spatie\LaravelSettings\Migrations\SettingsMigrator;

function resetPublishingStudioAdminBridgeState(): void
{
    app()->forgetInstance(CapellAdminManager::class);
    app()->forgetInstance(ExtensionPageRegistry::class);
    CapellAdmin::clearResolvedInstance(CapellAdminManager::class);
    CapellAdmin::clearAdminSurfaceContributions();
}

function createPublishingStudioBridgeWorkspaceFor(User $user, string $slug): Workspace
{
    /** @var Workspace $workspace */
    $workspace = Workspace::factory()->create([
        'name' => str($slug)->headline()->toString(),
        'slug' => $slug,
    ]);

    $workspace->forceFill([
        'created_by' => $user->getKey(),
        'updated_by' => $user->getKey(),
    ])->save();

    return $workspace;
}

function publishingStudioBridgeRelationManagerTable(): Table
{
    $livewire = Mockery::mock(HasTable::class);
    $livewire->shouldIgnoreMissing();
    $livewire->shouldReceive('makeFilamentTranslatableContentDriver')->andReturn(null)->byDefault();
    $livewire->shouldReceive('getTableFilterState')->andReturn([])->byDefault();
    $livewire->shouldReceive('isTableLoaded')->andReturnTrue()->byDefault();
    $livewire->shouldReceive('getTableArguments')->andReturn([])->byDefault();

    return Table::make($livewire);
}

it('registers publishing studio settings with only the workspaces switch', function (): void {
    $registry = resolve(SettingsSchemaRegistry::class);
    $components = PublishingStudioSettingsSchema::make(Schema::make());
    throw_unless($components[0] instanceof Toggle, RuntimeException::class, 'Expected the workspaces setting to be a toggle.');

    expect($registry->getSettingsClass('publishing_studio'))->toBe(PublishingStudioSettings::class)
        ->and($registry->getSchema('publishing_studio', 'PublishingStudioSettingsSchema'))->toBe(PublishingStudioSettingsSchema::class)
        ->and($components)->toHaveCount(1)
        ->and($components[0]->getName())->toBe('workspaces_enabled')
        ->and(property_exists(PublishingStudioSettings::class, 'enable_user_resource_bridge'))->toBeFalse();
});

it('registers the current publishing studio admin bridge surface', function (): void {
    resetPublishingStudioAdminBridgeState();

    (new PublishingStudioAdminBridge)->register(
        resolve(AdminBridgeRegistrar::class),
        AdminBridgeContextData::forPackage(PublishingStudioServiceProvider::$packageName),
    );

    $surfaceRegistry = CapellAdmin::getAdminSurfaceRegistry();
    $extensionPages = resolve(ExtensionPageRegistry::class)->entries();

    expect(collect(app()->tagged(UserResourceBridge::TAG))->contains(
        fn (object $bridge): bool => $bridge instanceof PublishingStudioUserSchemaExtender,
    ))->toBeTrue()
        ->and(CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main))->toContain(MyWorkQueueFilamentWidget::class)
        ->and(CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main))->toContain(RecentlyPublishedFilamentWidget::class)
        ->and(CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main))->toContain(WorkspaceActivityFilamentWidget::class)
        ->and($surfaceRegistry->resources())->toContain(WorkspaceResource::class)
        ->and($surfaceRegistry->resources())->toContain(PreviewLinkResource::class)
        ->and($extensionPages)->toContain([
            'packageName' => PublishingStudioServiceProvider::$packageName,
            'page' => ActivityTrailPage::class,
        ])
        ->and($extensionPages)->toContain([
            'packageName' => PublishingStudioServiceProvider::$packageName,
            'page' => ScheduledPublishingPage::class,
        ])
        ->and($extensionPages)->toContain([
            'packageName' => PublishingStudioServiceProvider::$packageName,
            'page' => StaleDraftsPage::class,
        ]);
});

it('keeps the legacy admin fallback when the bridge host is unavailable', function (): void {
    $host = new LegacyAdminBridgeFallbackHost;
    CapellAdmin::swap($host);

    try {
        new ReflectionMethod(AdminServiceProvider::class, 'registerFilamentExtensions')
            ->invoke(new AdminServiceProvider(app()));

        $taggedBridges = collect(app()->tagged(UserResourceBridge::TAG))
            ->map(fn (object $bridge): string => $bridge::class);
        $registeredSurfaceClasses = collect($host->surfaceContributions)->pluck('class');

        expect($taggedBridges)->toContain(PublishingStudioUserSchemaExtender::class)
            ->and(array_keys($host->dashboardFilamentWidgets))->toContain(MyWorkQueueFilamentWidget::class)
            ->and(array_keys($host->dashboardFilamentWidgets))->toContain(RecentlyPublishedFilamentWidget::class)
            ->and(array_keys($host->dashboardFilamentWidgets))->toContain(WorkspaceActivityFilamentWidget::class)
            ->and($host->dashboardFilamentWidgets[MyWorkQueueFilamentWidget::class])->toContain(DashboardEnum::Main)
            ->and($registeredSurfaceClasses)->toContain(WorkspaceResource::class)
            ->and($registeredSurfaceClasses)->toContain(PreviewLinkResource::class)
            ->and($registeredSurfaceClasses)->toContain(PublishingWorkflowPage::class)
            ->and($registeredSurfaceClasses)->toContain(ActivityTrailPage::class)
            ->and($registeredSurfaceClasses)->toContain(ScheduledPublishingPage::class)
            ->and($registeredSurfaceClasses)->toContain(StaleDraftsPage::class);
    } finally {
        app()->forgetInstance(CapellAdminManager::class);
        CapellAdmin::clearResolvedInstance(CapellAdminManager::class);
    }
});

it('supports the user screen even when an old install stored the bridge as off', function (): void {
    SettingsRepositoryFactory::create()->updatePropertiesPayload('publishing_studio', ['enable_user_resource_bridge' => false]);

    $user = User::factory()->create();
    $context = UserSchemaContextData::forEdit($user, [], 'default');

    expect(resolve(PublishingStudioUserSchemaExtender::class)->supports($context))->toBeTrue();
});

it('deletes the stored publishing studio user bridge setting', function (): void {
    $settingsMigrator = resolve(SettingsMigrator::class);

    expect($settingsMigrator->exists('publishing_studio.enable_user_resource_bridge'))->toBeTrue();

    $migration = require dirname(__DIR__, 2) . '/database/settings/2026_12_10_000001_delete_publishing_studio_single_value_settings.php';
    $migration->up();
    $migration->up();

    expect($settingsMigrator->exists('publishing_studio.enable_user_resource_bridge'))->toBeFalse();
});

it('adds content workflow sidebar summaries and relation managers for the edited user', function (): void {
    test()->actingAsAdmin();
    $user = User::factory()->create();
    $workspace = createPublishingStudioBridgeWorkspaceFor($user, 'bridge-workspace');

    WorkspaceApproval::query()->create([
        'workspace_id' => $workspace->getKey(),
        'actionable_type' => $user->getMorphClass(),
        'actionable_id' => $user->getKey(),
        'level' => 1,
        'action' => WorkspaceApprovalActionEnum::ChangesRequested,
    ]);
    WorkspaceFieldComment::query()->create([
        'workspace_id' => $workspace->getKey(),
        'entity_type' => Workspace::class,
        'entity_uuid' => $workspace->uuid,
        'field_path' => 'name',
        'author_type' => $user->getMorphClass(),
        'author_id' => $user->getKey(),
        'body' => 'Needs a clearer title.',
    ]);
    PreviewLink::query()->create([
        'workspace_id' => $workspace->getKey(),
        'token' => PreviewLink::generateToken(),
        'issued_by_type' => $user->getMorphClass(),
        'issued_by_id' => $user->getKey(),
        'issued_at' => now(),
        'expires_at' => now()->addDay(),
    ]);
    Version::query()->create([
        'uuid' => (string) str()->uuid(),
        'number' => 101,
        'manifest' => [],
        'published_by_type' => $user->getMorphClass(),
        'published_by_id' => $user->getKey(),
        'published_at' => now(),
    ]);

    $extender = resolve(PublishingStudioUserSchemaExtender::class);
    $context = UserSchemaContextData::forEdit($user, [], 'default');

    $sidebarComponents = $extender->extendSidebarComponents(Schema::make(), $context);
    $relationManagers = $extender->extendRelationManagers($user, [], $context);

    expect($extender->supports($context))->toBeTrue()
        ->and($sidebarComponents)->toHaveCount(1)
        ->and($sidebarComponents[0])->toBeInstanceOf(Section::class)
        ->and($relationManagers)->toContain(WorkspacesRelationManager::class)
        ->and($relationManagers)->toContain(WorkspaceApprovalsRelationManager::class)
        ->and($relationManagers)->toContain(WorkspaceFieldCommentsRelationManager::class)
        ->and($relationManagers)->toContain(PreviewLinksRelationManager::class)
        ->and($relationManagers)->toContain(VersionsRelationManager::class);

    expect(WorkspacesRelationManager::scopedQueryForUser($user)->count())->toBe(1)
        ->and(WorkspaceApprovalsRelationManager::scopedQueryForUser($user)->count())->toBe(1)
        ->and(WorkspaceFieldCommentsRelationManager::scopedQueryForUser($user)->count())->toBe(1)
        ->and(PreviewLinksRelationManager::scopedQueryForUser($user)->count())->toBe(1)
        ->and(VersionsRelationManager::scopedQueryForUser($user)->count())->toBe(1);
});

it('builds publishing studio user relation manager tables for the bridge surface', function (): void {
    $user = User::factory()->create();
    $relationManagers = [
        WorkspacesRelationManager::class,
        WorkspaceApprovalsRelationManager::class,
        WorkspaceFieldCommentsRelationManager::class,
        PreviewLinksRelationManager::class,
        VersionsRelationManager::class,
    ];

    foreach ($relationManagers as $relationManager) {
        $instance = new $relationManager;
        $table = $instance->table(publishingStudioBridgeRelationManagerTable());

        expect(trim($relationManager::getTitle($user, 'edit')))->not->toBeEmpty()
            ->and($table->getColumns())->not->toBeEmpty();
    }
});

it('does not support the bridge when publishing studio is registered but not installed', function (): void {
    CapellCore::forcePackageInstalled('capell-app/publishing-studio', false);

    $user = User::factory()->create();
    $context = UserSchemaContextData::forEdit($user, [], 'default');

    expect(resolve(PublishingStudioUserSchemaExtender::class)->supports($context))->toBeFalse();
});

it('relation managers only include records connected to the edited user', function (): void {
    test()->actingAsAdmin();
    $editedUser = User::factory()->create();
    $otherUser = User::factory()->create();
    $ownedWorkspace = createPublishingStudioBridgeWorkspaceFor($editedUser, 'owned-workspace');
    $otherWorkspace = createPublishingStudioBridgeWorkspaceFor($otherUser, 'other-workspace');

    WorkspaceApproval::query()->create([
        'workspace_id' => $ownedWorkspace->getKey(),
        'actionable_type' => $editedUser->getMorphClass(),
        'actionable_id' => $editedUser->getKey(),
        'level' => 1,
        'action' => WorkspaceApprovalActionEnum::Approved,
    ]);
    WorkspaceApproval::query()->create([
        'workspace_id' => $otherWorkspace->getKey(),
        'actionable_type' => $otherUser->getMorphClass(),
        'actionable_id' => $otherUser->getKey(),
        'level' => 1,
        'action' => WorkspaceApprovalActionEnum::Approved,
    ]);
    WorkspaceFieldComment::query()->create([
        'workspace_id' => $ownedWorkspace->getKey(),
        'entity_type' => Workspace::class,
        'entity_uuid' => $ownedWorkspace->uuid,
        'field_path' => 'name',
        'author_type' => $editedUser->getMorphClass(),
        'author_id' => $editedUser->getKey(),
        'body' => 'Owned comment.',
    ]);
    WorkspaceFieldComment::query()->create([
        'workspace_id' => $otherWorkspace->getKey(),
        'entity_type' => Workspace::class,
        'entity_uuid' => $otherWorkspace->uuid,
        'field_path' => 'name',
        'author_type' => $otherUser->getMorphClass(),
        'author_id' => $otherUser->getKey(),
        'body' => 'Other comment.',
    ]);
    PreviewLink::query()->create([
        'workspace_id' => $ownedWorkspace->getKey(),
        'token' => PreviewLink::generateToken(),
        'issued_by_type' => $editedUser->getMorphClass(),
        'issued_by_id' => $editedUser->getKey(),
        'issued_at' => now(),
        'expires_at' => now()->addDay(),
    ]);
    PreviewLink::query()->create([
        'workspace_id' => $otherWorkspace->getKey(),
        'token' => PreviewLink::generateToken(),
        'issued_by_type' => $otherUser->getMorphClass(),
        'issued_by_id' => $otherUser->getKey(),
        'issued_at' => now(),
        'expires_at' => now()->addDay(),
    ]);
    Version::query()->create([
        'uuid' => (string) str()->uuid(),
        'number' => 201,
        'manifest' => [],
        'published_by_type' => $editedUser->getMorphClass(),
        'published_by_id' => $editedUser->getKey(),
        'published_at' => now(),
    ]);
    Version::query()->create([
        'uuid' => (string) str()->uuid(),
        'number' => 202,
        'manifest' => [],
        'published_by_type' => $otherUser->getMorphClass(),
        'published_by_id' => $otherUser->getKey(),
        'published_at' => now(),
    ]);

    expect(WorkspacesRelationManager::scopedQueryForUser($editedUser)->pluck('id')->all())->toBe([$ownedWorkspace->getKey()])
        ->and(WorkspaceApprovalsRelationManager::scopedQueryForUser($editedUser)->pluck('actionable_id')->all())->toBe([$editedUser->getKey()])
        ->and(WorkspaceFieldCommentsRelationManager::scopedQueryForUser($editedUser)->pluck('author_id')->all())->toBe([$editedUser->getKey()])
        ->and(PreviewLinksRelationManager::scopedQueryForUser($editedUser)->pluck('issued_by_id')->all())->toBe([$editedUser->getKey()])
        ->and(VersionsRelationManager::scopedQueryForUser($editedUser)->pluck('published_by_id')->all())->toBe([$editedUser->getKey()]);
});

it('opens the lists on the page of a user, with what that user did', function (string $manager): void {
    test()->actingAsAdmin();
    $user = User::factory()->createOne();
    $mine = createPublishingStudioBridgeWorkspaceFor($user, 'mine');
    $other = createPublishingStudioBridgeWorkspaceFor(User::factory()->createOne(), 'other');

    $list = Livewire::test($manager, ['ownerRecord' => $user, 'pageClass' => EditUser::class])->loadTable()->assertOk();

    if ($manager === WorkspacesRelationManager::class) {
        $list->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$other]);
    }
})->with([
    PreviewLinksRelationManager::class,
    VersionsRelationManager::class,
    WorkspaceApprovalsRelationManager::class,
    WorkspaceFieldCommentsRelationManager::class,
    WorkspacesRelationManager::class,
]);
