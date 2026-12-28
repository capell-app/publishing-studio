<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests;

use AmidEsfahani\FilamentTinyEditor\TinyeditorServiceProvider;
use BezhanSalleh\FilamentShield\FilamentShieldServiceProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use Capell\Admin\Contracts\Extenders\PageEditExtender;
use Capell\Admin\Contracts\Extenders\PageResourcePageExtender;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Blog\Providers\BlogServiceProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Diagnostics\Providers\AdminServiceProvider as DiagnosticsAdminServiceProvider;
use Capell\Diagnostics\Providers\DiagnosticsServiceProvider;
use Capell\DiscoveryFoundation\Providers\DiscoveryFoundationServiceProvider;
use Capell\Frontend\Contracts\SettingsMigrationProviderInterface;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Capell\MigrationAssistant\Filament\Pages\ImportSitesPage;
use Capell\MigrationAssistant\Providers\AdminServiceProvider as MigrationAssistantAdminServiceProvider;
use Capell\MigrationAssistant\Providers\MigrationAssistantServiceProvider;
use Capell\Navigation\Providers\NavigationServiceProvider;
use Capell\PublishingStudio\Extenders\PublishingStudioPageEditExtender;
use Capell\PublishingStudio\Extenders\PublishingStudioPageResourcePageExtender;
use Capell\PublishingStudio\Filament\Clusters\PublishingStudioCluster;
use Capell\PublishingStudio\Filament\Pages\ActivityTrailPage;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
use Capell\PublishingStudio\Filament\Pages\PublishingWorkflowPage;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Filament\Pages\StaleDraftsPage;
use Capell\PublishingStudio\Filament\Resources\PreviewLinks\PreviewLinkResource;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Providers\AdminServiceProvider as PublishingStudioAdminServiceProvider;
use Capell\PublishingStudio\Providers\ConsoleServiceProvider as PublishingStudioConsoleServiceProvider;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tags\Providers\TagsServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\ManifestProviders;
use CodeWithDennis\FilamentSelectTree\FilamentSelectTreeServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Guava\IconPicker\IconPickerServiceProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use LaraZeus\SpatieTranslatable\SpatieTranslatableServiceProvider;
use Livewire\LivewireServiceProvider;
use MichalOravec\PaginateRoute\PaginateRouteServiceProvider;
use Override;
use Saade\FilamentAdjacencyList\FilamentAdjacencyListServiceProvider;
use Spatie\ImageOptimizer\Optimizers\Svgo;
use STS\FilamentImpersonate\FilamentImpersonateServiceProvider;
use Tanmuhittin\LaravelGoogleTranslate\LaravelGoogleTranslateServiceProvider;
use Tapp\FilamentAuthenticationLog\FilamentAuthenticationLogServiceProvider;

class PublishingStudioTestCase extends AbstractTestCase
{
    use CreatesAdminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->registerAndMigrateSettings(
            CapellCore::getSettingMigrations(),
            __DIR__ . '/../../../vendor/capell-app/core/database/settings',
        );
        $this->registerAndMigrateSettings(
            CapellAdmin::getSettingMigrations(),
            __DIR__ . '/../../../vendor/capell-app/admin/database/settings',
        );
        $this->registerAndMigrateSettings(
            resolve(SettingsMigrationProviderInterface::class)->getSettingMigrations(),
            __DIR__ . '/../../../vendor/capell-app/frontend/database/settings',
        );
        $this->registerAndMigrateSettings(
            [
                '2026_05_10_190867_01_add_publishing_studio_settings',
                '2026_12_10_120000_add_publishing_studio_workspaces_enabled_setting',
                '2026_12_26_120000_add_publishing_studio_approvals_setting',
            ],
            __DIR__ . '/../database/settings',
        );

        // Workspaces are off on a fresh install; most of these tests exercise them, so they start on.
        $this->setWorkspacesEnabled(true);
    }

    protected function tearDown(): void
    {
        WorkspaceContext::clear();
        Model::clearBootedModels();
        parent::tearDown();
    }

    protected function setWorkspacesEnabled(bool $enabled): void
    {
        $settings = resolve(PublishingStudioSettings::class);
        $settings->workspaces_enabled = $enabled;
        $settings->save();
    }

    protected function setApprovals(Site $site, bool $on): void
    {
        $settings = resolve(PublishingStudioSettings::class);
        $settings->approvals = [$site->id => $on] + ($settings->approvals ?? []);
        $settings->save();
    }

    /**
     * Record that the user has signed the workspace off in its current review round, without
     * moving the workspace out of review.
     */
    protected function signOff(Workspace $workspace, Model $user): WorkspaceApproval
    {
        return WorkspaceApproval::factory()->workspace($workspace)->actionable($user)->approved()->create();
    }

    #[Override]
    protected function getPackageServiceName(): string
    {
        return 'capell-publishing-studio';
    }

    /**
     * @return class-string[]
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            ActionsServiceProvider::class,
            SpatieTranslatableServiceProvider::class,
            TinyeditorServiceProvider::class,
            FilamentAuthenticationLogServiceProvider::class,
            FilamentServiceProvider::class,
            FilamentAdjacencyListServiceProvider::class,
            FilamentShieldServiceProvider::class,
            FilamentSelectTreeServiceProvider::class,
            FilamentImpersonateServiceProvider::class,
            FormsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            IconPickerServiceProvider::class,
            LaravelGoogleTranslateServiceProvider::class,
            SupportServiceProvider::class,
            SchemasServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            NotificationsServiceProvider::class,
            AdminServiceProvider::class,
            DiagnosticsServiceProvider::class,
            DiagnosticsAdminServiceProvider::class,
            MigrationAssistantServiceProvider::class,
            MigrationAssistantAdminServiceProvider::class,
            DiscoveryFoundationServiceProvider::class,
            HtmlCacheServiceProvider::class,
            FrontendServiceProvider::class,
            NavigationServiceProvider::class,
            PaginateRouteServiceProvider::class,
            LivewireServiceProvider::class,
            PublishingStudioServiceProvider::class,
            PublishingStudioAdminServiceProvider::class,
            PublishingStudioConsoleServiceProvider::class,
            AdminPanelProvider::class,
            BlogServiceProvider::class,
            ...ManifestProviders::for('tags'),
        ];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(DiscoveryFoundationServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(DiagnosticsServiceProvider::$packageName);
        $migrationAssistantPackagePath = realpath(__DIR__ . '/../../../vendor/capell-app/migration-assistant');

        if ($migrationAssistantPackagePath === false) {
            $migrationAssistantPackagePath = realpath(__DIR__ . '/../../migration-assistant');
        }

        if ($migrationAssistantPackagePath === false) {
            $migrationAssistantPackagePath = null;
        }

        CapellCore::forcePackageInstalled(MigrationAssistantServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(FrontendServiceProvider::$packageName);
        CapellCore::registerPackage(
            PublishingStudioServiceProvider::$packageName,
            path: realpath(__DIR__ . '/..') ?: null,
        );
        CapellCore::forcePackageInstalled(PublishingStudioServiceProvider::$packageName);
        $app->tag([PublishingStudioPageEditExtender::class], PageEditExtender::TAG);
        $app->tag([PublishingStudioPageResourcePageExtender::class], PageResourcePageExtender::TAG);
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(PublishingStudioCluster::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(WorkspaceResource::class, group: 'Workspace'));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(PreviewLinkResource::class, group: 'PreviewLink'));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(ImportSitesPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(ActivityTrailPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(PublishingWorkflowPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(ScheduledPublishingPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(StaleDraftsPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(PageReviewQueuePage::class));

        CapellCore::forcePackageInstalled('capell-app/navigation');
        CapellCore::registerPackage(
            TagsServiceProvider::$packageName,
            path: realpath(__DIR__ . '/../../tags') ?: null,
        );
        CapellCore::forcePackageInstalled(TagsServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(BlogServiceProvider::$packageName);

        $app->make(Repository::class)->set('media-library.media_model', Media::class);
        $app->make(Repository::class)->set('media-library.image_optimizers', [
            Svgo::class => [],
        ]);

        // Shield's super_admin Gate::before bypass is normally registered by FilamentShieldPlugin.
        // Since AdminPanelProvider does not include that plugin, we register the bypass here so
        // permission checks in policies never throw PermissionDoesNotExist for super_admin users.
        Gate::before(
            fn (mixed $user, string $ability): ?bool => $user?->hasRole('super_admin') ? true : null,
        );
    }

    #[Override]
    protected function registerPackageConfigs(Application $app, ?array $packages = null): void
    {
        parent::registerPackageConfigs($app, $packages);

        $this->registerPublishConfig('admin');
        $this->registerPublishConfig('frontend');
    }
}
