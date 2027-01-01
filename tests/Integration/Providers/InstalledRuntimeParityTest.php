<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\RuntimeRefresh\RefreshInstalledPackageRuntimeAction;
use Capell\Core\Data\Manifest\ExtensionProviderData;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Support\Runtime\RuntimeRoleProviderPolicy;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Core\Testing\Contracts\InstalledRuntimeContract;
use Capell\PublishingStudio\Filament\Pages\PublishingWorkflowPage;
use Capell\PublishingStudio\Filament\Settings\PublishingStudioSettingsSchema;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\SchedulerDelivery;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\SchedulerIcalToken;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Models\WorkspaceFieldComment;
use Capell\PublishingStudio\Providers\AdminServiceProvider;
use Capell\PublishingStudio\Providers\ConsoleServiceProvider;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\WorkspaceRegistry;
use Capell\Tests\Support\InstalledRuntimeParity;
use Capell\Tests\Support\InstalledRuntimeState;
use Capell\Tests\Support\InstalledRuntimeTestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;

it('matches fresh installed boot after in-process installation and repeated refresh', function (): void {
    InstalledRuntimeParity::assertPackage('publishing-studio');
});

it('offers every runtime role the provider of the prune command', function (RuntimeRole $role): void {
    // The runtime provider schedules pruning in the public role, but only the console provider registers the command.
    $manifest = InstalledRuntimeParity::manifest('publishing-studio');

    expect(new RuntimeRoleProviderPolicy()->extensionProviders(ExtensionProviderData::fromArray($manifest['providers']), $role))
        ->toContain(PublishingStudioServiceProvider::class, ConsoleServiceProvider::class);
})->with(RuntimeRole::deploymentRoles());

it('activates preloaded publishing surfaces and canonical routes once after installation', function (bool $scheduledPublishing, bool $pruning, int $expectedScheduleCount): void {
    InstalledRuntimeState::run(static function () use ($scheduledPublishing, $pruning, $expectedScheduleCount): void {
        $morphs = [
            'workspace' => Workspace::class,
            'workspace_approval' => WorkspaceApproval::class,
            'workspace_field_comment' => WorkspaceFieldComment::class,
            'version' => Version::class,
            'publishing_revision' => PublishingRevision::class,
            'scheduler_delivery' => SchedulerDelivery::class,
            'scheduler_event' => SchedulerEvent::class,
            'scheduler_ical_token' => SchedulerIcalToken::class,
            'preview_link' => PreviewLink::class,
        ];

        /** @return array<string, mixed> */
        $snapshot = static function (Application $app) use ($morphs): array {
            $routes = [];
            foreach ($app->make(Router::class)->getRoutes()->getRoutes() as $route) {
                if (in_array($route->getName(), ['capell-frontend.preview.exit', 'capell-publishing-studio.scheduler.ical'], true)) {
                    $routes[] = [$route->getName(), $route->uri(), $route->gatherMiddleware()];
                }
            }

            $morphBindings = [];
            foreach ($morphs as $alias => $modelClass) {
                $morphBindings[$alias] = [Relation::getMorphedModel($alias), Relation::getMorphAlias($modelClass)];
            }

            return [
                'pages' => array_values(array_filter(CapellAdmin::getAdminSurfaceRegistry()->pages(), static fn (string $page): bool => str_starts_with($page, 'Capell\\PublishingStudio\\'))),
                'draftables' => WorkspaceRegistry::modelClasses(),
                'morphs' => $morphBindings,
                'routes' => $routes,
                'settings' => $app->make(SettingsSchemaRegistry::class)->getSchemas('publishing_studio'),
                'creatingListeners' => count($app->make(Dispatcher::class)->getListeners('eloquent.creating: ' . Page::class)),
                'schedule' => array_values(array_map(
                    static fn (Event $event): array => [$event->description, $event->expression, $event->withoutOverlapping, $event->onOneServer],
                    array_filter($app->make(Schedule::class)->events(), static fn (Event $event): bool => str_starts_with($event->description ?? '', 'capell-publishing-studio-')),
                )),
            ];
        };

        InstalledRuntimeContract::assertParity(
            provider: PublishingStudioServiceProvider::class,
            boot: static fn (bool $installed): Application => InstalledRuntimeTestCase::boot(
                InstalledRuntimeParity::manifest('publishing-studio'),
                $installed,
                configureBoot: static function (Application $app) use ($scheduledPublishing, $pruning): void {
                    $app->make(Repository::class)->set([
                        'capell.publishing-studio.scheduled_publish_enabled' => $scheduledPublishing,
                        'capell.publishing-studio.prune_schedule_enabled' => $pruning,
                    ]);
                },
                sourceRoot: dirname(__DIR__, 3),
            ),
            snapshot: $snapshot,
            install: static function (Application $app): void {
                $router = $app->make(Router::class);
                $groups = $router->getGroupStack();
                $router->group(['as' => 'foreign.', 'prefix' => 'foreign'], static function () use ($app): void {
                    InstalledRuntimeTestCase::prepareLateInstallMigrations($app);
                    InstallPackageAction::run(CapellCore::getPackage(PublishingStudioServiceProvider::$packageName));
                });
                expect($router->getGroupStack())->toBe($groups);
            },
            refresh: static function (): void {
                $package = CapellCore::getPackage(PublishingStudioServiceProvider::$packageName);
                RefreshInstalledPackageRuntimeAction::run($package);
                RefreshInstalledPackageRuntimeAction::run($package);
            },
            assertAbsent: static function (Application $app) use ($snapshot): void {
                expect($app->getProvider(AdminServiceProvider::class))->toBeInstanceOf(AdminServiceProvider::class)
                    ->and($snapshot($app)['pages'])->toBe([])
                    ->and($snapshot($app)['schedule'])->toBe([])
                    ->and(WorkspaceRegistry::isRegistered(Page::class))->toBeFalse()
                    ->and(iterator_to_array($app->tagged('capell.publishing-studio.table_action_contributors')))->toHaveCount(1);
            },
            assertDeclared: static function (Application $app) use ($snapshot, $morphs, $expectedScheduleCount): void {
                expect($snapshot($app)['pages'])->toContain(PublishingWorkflowPage::class)
                    ->and(WorkspaceRegistry::isRegistered(Page::class))->toBeTrue()
                    ->and($snapshot($app)['routes'])->not->toBe([])
                    ->and($snapshot($app)['schedule'])->toHaveCount($expectedScheduleCount)
                    ->and($snapshot($app)['settings'])->toContain(PublishingStudioSettingsSchema::class);

                foreach ($morphs as $alias => $modelClass) {
                    expect(Relation::getMorphedModel($alias))->toBe($modelClass)
                        ->and(Relation::getMorphAlias($modelClass))->toBe($alias);
                }
            },
        );
    });
})->with([
    'scheduled publish' => [true, false, 1],
    'scheduled publish and pruning' => [true, true, 2],
    'disabled scheduling' => [false, true, 0],
]);
