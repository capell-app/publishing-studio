<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Providers;

use Capell\Admin\Contracts\Bridges\UserResourceBridge;
use Capell\Admin\Contracts\Dashboard\ContentHealthDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardActivityContributor;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardAttentionContributor;
use Capell\Admin\Contracts\Dashboard\DashboardAttentionRecoveryContributor;
use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Contracts\Dashboard\DashboardPageLanguageMatcher;
use Capell\Admin\Contracts\Dashboard\DashboardPublishingContributor;
use Capell\Admin\Contracts\Dashboard\DashboardWorkDataProvider;
use Capell\Admin\Contracts\Dashboard\DraftsSentForReview;
use Capell\Admin\Contracts\Dashboard\MyWorkQueueDataProvider;
use Capell\Admin\Contracts\Dashboard\RecentlyPublishedDataProvider;
use Capell\Admin\Contracts\Dashboard\SiteStatsDataProvider;
use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Data\Dashboard\DashboardActivityItemData;
use Capell\Admin\Data\Dashboard\DashboardPublicationItemData;
use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Widgets\Dashboard\MyWorkQueueFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\RecentlyPublishedFilamentWidget;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\Admin\Support\Dashboard\DashboardDeadline;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Admin\Support\Dashboard\DefaultSiteStatsDataProvider;
use Capell\Admin\Support\Dashboard\NullContentHealthDataProvider;
use Capell\Admin\Support\Dashboard\NullDashboardWorkDataProvider;
use Capell\Admin\Support\Dashboard\NullMyWorkQueueDataProvider;
use Capell\Admin\Support\Dashboard\NullRecentlyPublishedDataProvider;
use Capell\Core\Events\PageSaved;
use Capell\Core\Models\Page;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Capell\Core\Support\Settings\SettingsGroupMetadata;
use Capell\PublishingStudio\Actions\DashboardReports\BuildContentSchedulerEventsAction;
use Capell\PublishingStudio\Bridges\PublishingStudioAdminBridge;
use Capell\PublishingStudio\Contracts\WorkspaceTableActionContributor;
use Capell\PublishingStudio\Data\SchedulerEventData;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Exceptions\RecordInUseException;
use Capell\PublishingStudio\Extenders\PublishingStudioUserSchemaExtender;
use Capell\PublishingStudio\Filament\Clusters\PublishingStudioCluster;
use Capell\PublishingStudio\Filament\Pages\ActivityTrailPage;
use Capell\PublishingStudio\Filament\Pages\PageReviewQueuePage;
use Capell\PublishingStudio\Filament\Pages\PublishingWorkflowPage;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Filament\Pages\StaleDraftsPage;
use Capell\PublishingStudio\Filament\Resources\PreviewLinks\PreviewLinkResource;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Filament\Settings\Contributors\DefaultDashboardSettingsContributor;
use Capell\PublishingStudio\Filament\Settings\Contributors\SystemHealthSettingsContributor;
use Capell\PublishingStudio\Filament\Settings\PublishingStudioSettingsSchema;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceActivityFilamentWidget;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceMergeHistoryFilamentWidget;
use Capell\PublishingStudio\Listeners\SendWorkspaceStateNotification;
use Capell\PublishingStudio\Livewire\ApprovalNotice;
use Capell\PublishingStudio\Livewire\DiffPanel;
use Capell\PublishingStudio\Livewire\EditorialTimeline;
use Capell\PublishingStudio\Livewire\FieldCommentThread;
use Capell\PublishingStudio\Livewire\ReleaseWorkspaceSummaryPanel;
use Capell\PublishingStudio\Livewire\WorkspaceApprovalHistory;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Policies\PreviewLinkPolicy;
use Capell\PublishingStudio\Policies\WorkspacePolicy;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\Support\Dashboard\ApprovalRequestsDataProvider;
use Capell\PublishingStudio\Support\Dashboard\DraftsWaitingForReview;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceContentHealthDataProvider;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardActivityContributor;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardApprovalsDataProvider;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardAttentionContributor;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardAttentionRecoveryContributor;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardContentCountContributor;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardPageLanguageMatcher;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardPublishingContributor;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardWorkDataProvider;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceMyWorkQueueDataProvider;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceRecentlyPublishedDataProvider;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceSiteStatsDataProvider;
use Capell\PublishingStudio\Support\WaitingForReview;
use Capell\PublishingStudio\Support\WaitingForReviewStatus;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Capell\PublishingStudio\WorkspacePeekPreviewActionContributor;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Override;
use Throwable;

class AdminServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    #[Override]
    public function register(): void
    {
        $this->app->tag(
            [WorkspacePeekPreviewActionContributor::class],
            WorkspaceTableActionContributor::TAG,
        );

        $this->registerInstalledRuntime(PublishingStudioServiceProvider::$packageName, 'admin');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'capell-publishing-studio');
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-publishing-studio');

    }

    protected function bootInstalledRuntime(): void
    {
        $this->registerFilamentExtensions()
            ->registerDashboardSettingsContributors()
            ->registerSettingsSchemas()
            ->registerDashboardDataProviders()
            ->registerOverviewStats()
            ->registerLivewireComponents()
            ->registerEventListeners()
            ->registerPolicies();
    }

    private function registerSettingsSchemas(): self
    {
        resolve(PackageSurfaceRegistrar::class)->settingsClass('publishing_studio', PublishingStudioSettings::class);
        resolve(PackageSurfaceRegistrar::class)->settingsSchema('publishing_studio', PublishingStudioSettingsSchema::class);

        resolve(PackageSurfaceRegistrar::class)->settingsMetadata(new SettingsGroupMetadata(
            group: 'publishing_studio',
            label: 'capell-publishing-studio::workspace.settings.group',
            icon: Heroicon::OutlinedDocumentCheck,
            navigationGroup: 'settings',
            navigationSort: 110,
            packageName: PublishingStudioServiceProvider::$packageName,
        ));
        CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
            packageName: PublishingStudioServiceProvider::$packageName,
            label: 'capell-publishing-studio::workspace.settings.group',
            settingsGroup: 'publishing_studio',
            icon: Heroicon::OutlinedDocumentCheck,
        ));

        return $this;
    }

    private function registerDashboardSettingsContributors(): self
    {
        $this->app->tag(
            [DefaultDashboardSettingsContributor::class, SystemHealthSettingsContributor::class],
            DashboardSettingsContributor::TAG,
        );

        return $this;
    }

    private function registerDashboardDataProviders(): self
    {
        $this->app->tag([WorkspaceDashboardContentCountContributor::class], DashboardContentCountContributor::TAG);

        if (interface_exists(DashboardPageLanguageMatcher::class)) {
            $this->app->extend(DashboardPageLanguageMatcher::class, static fn ($base): WorkspaceDashboardPageLanguageMatcher => new WorkspaceDashboardPageLanguageMatcher($base));
        }

        if (class_exists(DashboardSiteEvaluator::class)
            && class_exists(DashboardDeadline::class)
            && property_exists(DashboardPublicationItemData::class, 'readinessLabel')
            && property_exists(DashboardActivityItemData::class, 'eventLabel')) {
            foreach ([
                DashboardAttentionContributor::class => interface_exists(DashboardAttentionRecoveryContributor::class)
                    ? WorkspaceDashboardAttentionRecoveryContributor::class : WorkspaceDashboardAttentionContributor::class,
                DashboardPublishingContributor::class => WorkspaceDashboardPublishingContributor::class,
                DashboardActivityContributor::class => WorkspaceDashboardActivityContributor::class,
            ] as $contract => $contributor) {
                if (interface_exists($contract)) {
                    $this->app->tag([$contributor], $contract::TAG);
                }
            }
        }

        if (interface_exists(DashboardApprovalsDataProvider::class) && class_exists(DashboardSiteEvaluator::class)
            && class_exists(DashboardDeadline::class)) {
            $this->app->bind(
                DashboardApprovalsDataProvider::class,
                fn (): DashboardApprovalsDataProvider => PublishingStudioSettings::workspacesEnabled()
                    ? $this->app->make(WorkspaceDashboardApprovalsDataProvider::class)
                    : $this->app->make(ApprovalRequestsDataProvider::class),
            );
        }

        $this->app->scoped(WaitingForReview::class);
        $this->app->extend(PageTableStatusResolver::class, static fn (PageTableStatusResolver $statuses): PageTableStatusResolver => new WaitingForReviewStatus($statuses));

        // Core without "Your work" for sent drafts still boots.
        if (interface_exists(DraftsSentForReview::class)) {
            $this->app->singleton(DraftsSentForReview::class, DraftsWaitingForReview::class);
        }

        if (interface_exists(DashboardWorkDataProvider::class) && class_exists(DashboardSiteEvaluator::class)
            && class_exists(DashboardDeadline::class)) {
            $this->app->bind(
                DashboardWorkDataProvider::class,
                fn (): DashboardWorkDataProvider => PublishingStudioSettings::workspacesEnabled()
                    ? $this->app->make(WorkspaceDashboardWorkDataProvider::class)
                    : $this->app->make(NullDashboardWorkDataProvider::class),
            );
        }

        $this->app->bind(
            ContentHealthDataProvider::class,
            fn (): ContentHealthDataProvider => WorkspaceSchema::isReady()
                ? $this->app->make(WorkspaceContentHealthDataProvider::class)
                : $this->app->make(NullContentHealthDataProvider::class),
        );

        $this->app->bind(
            MyWorkQueueDataProvider::class,
            fn (): MyWorkQueueDataProvider => WorkspaceSchema::isShown()
                ? $this->app->make(WorkspaceMyWorkQueueDataProvider::class)
                : $this->app->make(NullMyWorkQueueDataProvider::class),
        );

        // Core's view of this list, up to 1.0.100 at least, names Carbon without its namespace. It failed with the first page in it.
        if (! class_exists('Carbon')) {
            AliasLoader::getInstance()->alias('Carbon', CarbonImmutable::class);
        }

        $this->app->bind(
            RecentlyPublishedDataProvider::class,
            fn (): RecentlyPublishedDataProvider => WorkspaceSchema::isReady()
                ? $this->app->make(WorkspaceRecentlyPublishedDataProvider::class)
                : $this->app->make(NullRecentlyPublishedDataProvider::class),
        );

        $this->app->bind(
            SiteStatsDataProvider::class,
            fn (): SiteStatsDataProvider => WorkspaceSchema::isShown()
                ? $this->app->make(WorkspaceSiteStatsDataProvider::class)
                : $this->app->make(DefaultSiteStatsDataProvider::class),
        );

        return $this;
    }

    private function registerLivewireComponents(): self
    {
        Livewire::component('capell-publishing-studio::approval-notice', ApprovalNotice::class);
        Livewire::component('capell-publishing-studio::workspace-approval-history', WorkspaceApprovalHistory::class);
        Livewire::component('capell-publishing-studio::release-workspace-summary-panel', ReleaseWorkspaceSummaryPanel::class);
        Livewire::component('capell-publishing-studio::field-comment-thread', FieldCommentThread::class);
        Livewire::component('capell-publishing-studio::editorial-timeline', EditorialTimeline::class);
        Livewire::component('capell-publishing-studio::diff-panel', DiffPanel::class);

        if (method_exists(Livewire::getFacadeRoot(), 'addNamespace')) {
            Livewire::addNamespace(
                namespace: 'capell-publishing-studio',
                classNamespace: 'Capell\\PublishingStudio\\Livewire',
                classPath: __DIR__ . '/../Livewire',
            );
        }

        return $this;
    }

    private function registerFilamentExtensions(): self
    {
        if ($this->supportsAdminBridges()) {
            CapellAdmin::registerAdminBridge(PublishingStudioServiceProvider::$packageName, PublishingStudioAdminBridge::class);
            CapellAdmin::bootAdminBridges(PublishingStudioServiceProvider::$packageName);

            return $this;
        }

        $this->app->tag(
            [PublishingStudioUserSchemaExtender::class],
            UserResourceBridge::TAG,
        );

        CapellAdmin::registerDashboardFilamentWidget(MyWorkQueueFilamentWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardFilamentWidget(RecentlyPublishedFilamentWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardFilamentWidget(WorkspaceActivityFilamentWidget::class, DashboardEnum::Main);
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(PublishingStudioCluster::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(WorkspaceResource::class, group: 'Workspace'));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::resource(PreviewLinkResource::class, group: 'PreviewLink'));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(PublishingWorkflowPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(ActivityTrailPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(ScheduledPublishingPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(StaleDraftsPage::class));
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(PageReviewQueuePage::class));

        return $this;
    }

    private function supportsAdminBridges(): bool
    {
        try {
            $admin = CapellAdmin::getFacadeRoot();
        } catch (Throwable) {
            return false;
        }

        return is_object($admin)
            && method_exists($admin, 'registerAdminBridge')
            && method_exists($admin, 'bootAdminBridges')
            && class_exists(PublishingStudioAdminBridge::class)
            && class_exists(AdminBridgeRegistrar::class);
    }

    private function registerOverviewStats(): self
    {
        foreach (SchedulerEventTypeEnum::cases() as $eventType) {
            CapellAdmin::registerOverviewStat(
                key: 'content_scheduler.' . $eventType->value,
                label: fn (): string => $eventType->getLabel(),
                value: fn (): int => $this->contentSchedulerCount($eventType),
                group: fn (): string => __('capell-publishing-studio::scheduler.title'),
                color: $eventType->getColor(),
                sort: 160 + $this->contentSchedulerSort($eventType),
                settingsKey: 'content_scheduler',
                settingsLabel: fn (): string => __('capell-publishing-studio::scheduler.title'),
            );
        }

        return $this;
    }

    private function contentSchedulerCount(SchedulerEventTypeEnum $eventType): int
    {
        return BuildContentSchedulerEventsAction::run()
            ->filter(fn (SchedulerEventData $event): bool => $event->eventType === $eventType)
            ->count();
    }

    private function contentSchedulerSort(SchedulerEventTypeEnum $eventType): int
    {
        return match ($eventType) {
            SchedulerEventTypeEnum::Publish => 1,
            SchedulerEventTypeEnum::Unpublish => 2,
            SchedulerEventTypeEnum::Embargo => 3,
            SchedulerEventTypeEnum::ReviewReminder => 4,
        };
    }

    private function registerEventListeners(): self
    {
        Event::listen(WorkspaceStateChanged::class, SendWorkspaceStateNotification::class);

        $clearMergeHistoryCache = static function (): void {
            // With the database cache, clearing inside the save would keep everyone else who saves waiting.
            DB::afterCommit(static fn () => Cache::forget(WorkspaceMergeHistoryFilamentWidget::CACHE_KEY));
        };

        // Whichever screen the save came from, the person is told in words, and the form stays as they left it.
        Livewire::listen('exception', static function (object $component, Throwable $exception, Closure $stopPropagation): void {
            if ($exception instanceof RecordInUseException) {
                Notification::make('record-in-use')->title(__('capell-publishing-studio::workspace.record_in_use.title'))->body($exception->getMessage())->danger()->persistent()->send();
                $stopPropagation();
            }
        });

        Event::listen(PageSaved::class, $clearMergeHistoryCache);
        Event::listen(WorkspaceStateChanged::class, $clearMergeHistoryCache);
        Page::created($clearMergeHistoryCache);

        return $this;
    }

    private function registerPolicies(): self
    {
        Gate::policy(Workspace::class, WorkspacePolicy::class);
        Gate::policy(PreviewLink::class, PreviewLinkPolicy::class);

        return $this;
    }
}
