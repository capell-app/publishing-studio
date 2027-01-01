<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Providers;

use Capell\Admin\Contracts\Extenders\PageEditExtender;
use Capell\Admin\Contracts\Extenders\PageExportExtender;
use Capell\Admin\Contracts\Extenders\PageHeaderActionExtender;
use Capell\Admin\Contracts\Extenders\PageResourcePageExtender;
use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Capell\Admin\Contracts\Extenders\PageTableExtender;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Events\DatabaseSchemaChanged;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\HtmlCache\Support\Cache\AnonymousSessionPages;
use Capell\MigrationAssistant\Contracts\ImportTargetGuard;
use Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver;
use Capell\MigrationAssistant\Contracts\PageCollisionDetector;
use Capell\MigrationAssistant\Contracts\PageDraftCopier;
use Capell\MigrationAssistant\Contracts\PageImportDestination;
use Capell\MigrationAssistant\Contracts\PageImportTargetResolver;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\EnsurePublishingStudioPermissionsAction;
use Capell\PublishingStudio\BelongsToWorkspace;
use Capell\PublishingStudio\Contributors\DraftableReleaseWorkspaceItemContributor;
use Capell\PublishingStudio\Events\WorkspaceEventDispatcher;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Extenders\PageReviewHeaderActionExtender;
use Capell\PublishingStudio\Extenders\PagesInWorkspacesWidgetExtender;
use Capell\PublishingStudio\Extenders\PublishingStudioPageEditExtender;
use Capell\PublishingStudio\Extenders\PublishingStudioPageExportExtender;
use Capell\PublishingStudio\Extenders\PublishingStudioPageResourcePageExtender;
use Capell\PublishingStudio\Extenders\PublishingStudioPageTableExtender;
use Capell\PublishingStudio\Http\Livewire\WorkspacePageDraftHandler;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Listeners\AnnounceWorkspaceTransitionToCore;
use Capell\PublishingStudio\Listeners\StampWorkspaceOnActivity;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\SchedulerDelivery;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\SchedulerIcalToken;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Models\WorkspaceFieldComment;
use Capell\PublishingStudio\PublishScheduledPublishingStudioJob;
use Capell\PublishingStudio\References\RecordReference;
use Capell\PublishingStudio\References\RecordRule;
use Capell\PublishingStudio\ReleaseWorkspaceItemRegistry;
use Capell\PublishingStudio\Support\ApprovalHistory;
use Capell\PublishingStudio\Support\DraftContent;
use Capell\PublishingStudio\Support\FirstInstall;
use Capell\PublishingStudio\Support\PageFormWhileWaiting;
use Capell\PublishingStudio\Support\PageWords;
use Capell\PublishingStudio\Support\PublishingStudioImportTargetGuard;
use Capell\PublishingStudio\Support\PublishingStudioManager;
use Capell\PublishingStudio\Support\PublishingStudioMigrationAssistantContextResolver;
use Capell\PublishingStudio\Support\PublishingStudioPageDraftCopier;
use Capell\PublishingStudio\Support\PublishingStudioPageImportDestination;
use Capell\PublishingStudio\Support\PublishingStudioPageImportTargetResolver;
use Capell\PublishingStudio\Support\PublishingStudioPageUrlCollisionDetector;
use Capell\PublishingStudio\Support\RecordIdentity;
use Capell\PublishingStudio\Support\RefuseSecondLiveCopy;
use Capell\PublishingStudio\Support\RenderHooks\WorkspacePreviewPillHook;
use Capell\PublishingStudio\Support\SiteApprovals;
use Capell\PublishingStudio\Support\Upgrade\JoinPageVisitsUpgradeStep;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceContextScope;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Routing\Registrar as Router;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Override;
use ReflectionProperty;
use Spatie\Activitylog\Models\Activity;

final class PublishingStudioServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    /** @var list<class-string<Model>> */
    public const array ADVANCED_EDITORIAL_MODELS = [
        Workspace::class,
        WorkspaceApproval::class,
        WorkspaceFieldComment::class,
    ];

    public static string $packageName = 'capell-app/publishing-studio';

    #[Override]
    public function register(): void
    {
        // The registry is process-wide static state, but every application boot repeats the
        // registrations: start each boot clean so models registered by an application booted
        // earlier in this process (a sharded test run) never leak into this one. Other packages
        // register their draftables while booting, after every provider has registered.
        WorkspaceRegistry::reset();

        $this->mergeConfigFrom(__DIR__ . '/../../config/publishing-studio.php', 'capell.publishing-studio');

        $this->app->register(AdminServiceProvider::class);
        $this->app->singleton(ReleaseWorkspaceItemRegistry::class);

        Event::listen(WorkspaceStateChanged::class, AnnounceWorkspaceTransitionToCore::class);

        // Capell's installer sends the first, `migrate` on its own only the second. A table that was read before its
        // workspace columns were there would show the rows of every workspace for as long as this process runs.
        Event::listen([DatabaseSchemaChanged::class, MigrationsEnded::class], static function (): void {
            WorkspaceContextScope::flushWorkspaceColumnCache();
        });
        $this->registerInstalledRuntime(self::$packageName);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-publishing-studio');
        // Before the package is on: its first migrations run before Core switches it on.
        FirstInstall::watch();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../config/publishing-studio.php' => config_path('capell/publishing-studio.php'),
            ], 'capell-publishing-studio-config');
        }

    }

    protected function bootInstalledRuntime(): void
    {
        $this
            ->registerModels()
            ->registerServices()
            ->ensurePermissions()
            ->registerExtenders()
            ->registerPackageAssets()
            ->registerMorphMap()
            ->registerWorkspaceDraftables()
            ->registerReleaseWorkspaceItemContributors()
            ->registerPageTypeDraftables()
            ->applyBehaviorToDraftableModels()
            ->registerBuilderMacros()
            ->registerMiddleware()
            ->keepPreviewVisitorsOutOfSharedPages()
            ->registerEventListeners()
            ->registerFrontendRenderHooks()
            ->registerSchedule();

    }

    private function registerSchedule(): self
    {
        // The install provider owns initial bootstrap; the hook also supports late activation.
        if (! $this->app->runningInConsole() || ! $this->app->isBooted()) {
            return $this;
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            if (config('capell.publishing-studio.scheduled_publish_enabled', true) !== true) {
                return;
            }

            // The install provider may already have contributed these named schedules at boot.
            $registered = array_map(static fn (ScheduledEvent $event): ?string => $event->description, $schedule->events());

            if (! in_array('capell-publishing-studio-scheduled-publish', $registered, true)) {
                $schedule->job(new PublishScheduledPublishingStudioJob)
                    ->everyMinute()
                    ->withoutOverlapping()
                    ->name('capell-publishing-studio-scheduled-publish')
                    ->onOneServer();
            }

            if (config('capell.publishing-studio.prune_schedule_enabled', false) !== true
                || in_array('capell-publishing-studio-prune', $registered, true)) {
                return;
            }

            $cron = config()->string('capell.publishing-studio.prune_schedule_cron', '15 3 * * *');

            $schedule->command('capell:publishing-studio:prune')
                ->cron($cron)
                ->withoutOverlapping()
                ->name('capell-publishing-studio-prune')
                ->onOneServer();
        });

        return $this;
    }

    private function registerModels(): self
    {
        resolve(PackageSurfaceRegistrar::class)->models([
            ApprovalRequest::class,
            PreviewLink::class,
            PublishingRevision::class,
            SchedulerDelivery::class,
            SchedulerEvent::class,
            SchedulerIcalToken::class,
            Version::class,
            ...self::ADVANCED_EDITORIAL_MODELS,
        ]);

        return $this;
    }

    private function registerServices(): self
    {
        $this->app->singleton(PublishingStudioManager::class, fn (): PublishingStudioManager => new PublishingStudioManager);
        $this->app->singleton(WorkspaceEventDispatcher::class);
        // Bound whatever the switches say, so that the copies in a workspace open and can be finished. Whether it
        // also takes a new change is up to stagesChangesTo().
        $this->app->singleton(WorkspacePageDraftHandler::class);
        $this->app->alias(WorkspacePageDraftHandler::class, PageReviewGuard::HANDLER);
        $this->app->singleton(PageApprovals::class, SiteApprovals::class);
        $this->app->singleton(MigrationAssistantContextResolver::class, PublishingStudioMigrationAssistantContextResolver::class);
        $this->app->singleton(ImportTargetGuard::class, PublishingStudioImportTargetGuard::class);
        $this->app->singleton(PageImportTargetResolver::class, PublishingStudioPageImportTargetResolver::class);
        $this->app->singleton(PageImportDestination::class, PublishingStudioPageImportDestination::class);
        $this->app->singleton(PageCollisionDetector::class, PublishingStudioPageUrlCollisionDetector::class);
        $this->app->singleton(PageDraftCopier::class, PublishingStudioPageDraftCopier::class);

        return $this;
    }

    private function ensurePermissions(): self
    {
        // The permission rows are only read once someone is signed in, so the sync waits for
        // the first authenticated user instead of probing the schema while the app boots.
        $synced = false;

        Event::listen(Authenticated::class, static function () use (&$synced): void {
            if ($synced) {
                return;
            }

            $synced = true;
            $table = config('permission.table_names.permissions', 'permissions');

            if (is_string($table) && resolve(RuntimeSchemaState::class)->hasTable($table)) {
                EnsurePublishingStudioPermissionsAction::run();
            }
        });

        return $this;
    }

    private function registerExtenders(): self
    {
        $this->app->tag([JoinPageVisitsUpgradeStep::class], JoinPageVisitsUpgradeStep::TAG);
        $this->app->tag([PublishingStudioPageTableExtender::class], PageTableExtender::TAG);
        $this->app->tag([PagesInWorkspacesWidgetExtender::class], PageResourceWidgetExtender::TAG);
        $this->app->tag([PublishingStudioPageEditExtender::class], PageEditExtender::TAG);
        $this->app->tag([PageReviewHeaderActionExtender::class], PageHeaderActionExtender::TAG);
        $this->app->tag([PublishingStudioPageExportExtender::class], PageExportExtender::TAG);
        $this->app->tag([PublishingStudioPageResourcePageExtender::class], PageResourcePageExtender::TAG);
        PageFormWhileWaiting::register();
        ApprovalHistory::register();

        return $this;
    }

    private function registerPackageAssets(): self
    {
        $router = $this->app->make(\Illuminate\Routing\Router::class);
        $groupStack = new ReflectionProperty($router, 'groupStack');
        $previousGroups = $groupStack->getValue($router);
        $groupStack->setValue($router, []);
        try {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/web.php');
        } finally {
            $groupStack->setValue($router, $previousGroups);
        }

        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'capell-publishing-studio');

        return $this;
    }

    private function registerMorphMap(): self
    {
        Relation::morphMap([
            'workspace' => Workspace::class,
            'workspace_approval' => WorkspaceApproval::class,
            'workspace_field_comment' => WorkspaceFieldComment::class,
            'version' => Version::class,
            'publishing_revision' => PublishingRevision::class,
            'scheduler_delivery' => SchedulerDelivery::class,
            'scheduler_event' => SchedulerEvent::class,
            'scheduler_ical_token' => SchedulerIcalToken::class,
            'preview_link' => PreviewLink::class,
            'approval_request' => ApprovalRequest::class,
        ]);

        return $this;
    }

    private function registerWorkspaceDraftables(): self
    {
        // An editor with a workspace open can copy one of these into it, and nothing stored says which live row the
        // copy came from: there is no uuid, or the uuid has to be unique across copies.
        foreach ([
            Site::class,
            SiteDomain::class,
            Blueprint::class,
            Theme::class,
            Language::class,
            Media::class,
            PageUrl::class,
            AssetAttachment::class,
        ] as $modelClass) {
            $this->registerDraftableModel($modelClass, RecordRule::goesLiveBeside('no uuid that a copy can share with its live row'));
        }

        // Many pages use one layout, and other packages keep its id, so publishing a draft of it changes the live row itself.
        $this->registerDraftableModel(Layout::class, RecordRule::updatesLive(nameColumn: 'key', references: [
            RecordReference::linkColumn('pages', 'layout_id'),
            RecordReference::linkColumn('articles', 'layout_id'),
            RecordReference::linkColumn('events', 'layout_id'),
            RecordReference::linkColumn('extension_cookbook_guides', 'layout_id'),
            RecordReference::linkColumn('layout_preset_usages', 'layout_id'),
            RecordReference::linkColumn('layout_preset_sync_results', 'layout_id'),
            RecordReference::linkColumn('layout_bulk_change_results', 'layout_id'),
            RecordReference::linkColumn('layout_content_snapshots', 'layout_id'),
            RecordReference::linkColumn('public_widget_snapshots', 'layout_id'),
            RecordReference::linkColumn('capell_public_render_contract_events', 'layout_id'),
        ]));

        WorkspaceRegistry::register(Page::class, rule: RecordRule::replacesLive(
            references: [
                RecordReference::treeParent('pages'),
                RecordReference::linkColumn('page_property_values', 'referenced_page_id'),
                RecordReference::linkColumn('term_property_values', 'referenced_page_id'),
                RecordReference::linkColumn('broken_links', 'page_id'),
                RecordReference::linkColumn('page_seo_snapshots', 'page_id'),
                RecordReference::linkColumn('page_speed_audit_results', 'page_id'),
                RecordReference::linkColumn('ai_discovery_page_profiles', 'page_id'),
                RecordReference::linkColumn('ai_discovery_snapshots', 'page_id'),
                RecordReference::linkColumn('aeo_publish_observation_requests', 'page_id'),
                RecordReference::linkColumn('campaign_landing_pages', 'page_id'),
                RecordReference::linkColumn('shop_product_pages', 'page_id'),
                RecordReference::linkColumn('extension_cookbook_entries', 'related_page_id'),
                RecordReference::contentColumn('page_term', 'page_id')->copiedToDraft(),
                RecordReference::contentColumn('page_property_values', 'page_id')->copiedToDraft(),
                RecordReference::columnStays('aeo_pre_publication_captures', 'page_id', 'what this copy said before it was published'),
                RecordReference::columnStays('capell_ai_creator_draft_operations', 'page_id', 'history'),
                RecordReference::columnStays('capell_public_render_contract_events', 'page_id', 'history'),
            ],
            jsonKeys: ['page_id', 'page_ids', 'canonical_page_id'],
        ));

        // Words belong to a page, article or event, so Publisher settles that record first:
        // PageWords retargets and deletes conflicting live translations before
        // Translation rows are flipped to workspace_id = 0.
        // Translations have no uuid; the unique key identifies the live row a
        // workspace translation replaces (inline-editor approvals fork only
        // the translation, not the page).
        if (! WorkspaceRegistry::isRegistered(Translation::class)) {
            WorkspaceRegistry::register(
                Translation::class,
                naturalKey: ['language_id', 'translatable_type', 'translatable_id'],
                rule: RecordRule::replacesLive(references: [RecordReference::linkColumn('page_property_values', 'translation_id')], belongsToAnother: true),
            );
        }

        return $this;
    }

    private function registerReleaseWorkspaceItemContributors(): self
    {
        $this->app->make(ReleaseWorkspaceItemRegistry::class)->register(DraftableReleaseWorkspaceItemContributor::class);

        return $this;
    }

    private function registerPageTypeDraftables(): self
    {
        CapellCore::getPageTypes()
            ->pluck('model')
            ->filter(fn (mixed $modelClass): bool => is_string($modelClass) && is_a($modelClass, Model::class, true))
            ->each(function (string $modelClass): void {
                /** @var class-string<Model> $modelClass */
                $this->registerDraftableModel($modelClass, is_a($modelClass, Pageable::class, true)
                    ? RecordRule::replacesLive()
                    : RecordRule::goesLiveBeside('no uuid that a copy can share with its live row'));
            });

        return $this;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function registerDraftableModel(string $modelClass, RecordRule $rule): void
    {
        if (WorkspaceRegistry::isRegistered($modelClass)) {
            return;
        }

        WorkspaceRegistry::register($modelClass, rule: $rule);
    }

    private function applyBehaviorToDraftableModels(): self
    {
        // A replica is a new record. With the original's uuid, publishing either would take the other off live.
        // Workspace code that wants another copy of the same record sets the uuid back.
        Event::listen('eloquent.replicating: *', static function (string $event, array $payload): void {
            $replica = $payload[0] ?? null;

            if ($replica instanceof Model && WorkspaceRegistry::isRegistered($replica::class) && ($replica->getAttributes()['uuid'] ?? null) !== null) {
                $replica->setAttribute('uuid', (string) Str::uuid());
            }
        });

        foreach (WorkspaceRegistry::modelClasses() as $modelClass) {
            if (is_a($modelClass, Pageable::class, true)) {
                // Restoring a page brings back every address deleted with it, so one it replaced must not be among them.
                $modelClass::deleting(static function (Model $page): void {
                    if ($page->exists && (int) $page->getAttribute('workspace_id') === 0 && ! WorkspaceContext::current() instanceof Workspace) {
                        new PageWords()->handBackReplaced($page, new RecordIdentity()->otherVersions($page));
                    }
                });

                Event::listen('eloquent.restoring: ' . $modelClass, static fn (Model $page): ?bool => RefuseSecondLiveCopy::allows($page) ? null : false);
                Event::listen('eloquent.updated: ' . $modelClass, static function (Model $page): void {
                    ApprovalRequest::endOncePublished($page);
                });
                Event::listen('eloquent.forceDeleted: ' . $modelClass, static function (Model $page): void {
                    ApprovalRequest::forget($page);
                });
            }

            if (in_array(BelongsToWorkspace::class, class_uses_recursive($modelClass), true)) {
                continue;
            }

            $modelClass::addGlobalScope(new WorkspaceContextScope);

            $modelClass::creating(static function (Model $record): void {
                $activeWorkspaceId = WorkspaceContext::currentId();

                if ($activeWorkspaceId === null) {
                    return;
                }

                $currentWorkspaceId = $record->getAttribute('workspace_id');
                if ($currentWorkspaceId === null || (int) $currentWorkspaceId === 0) {
                    $record->setAttribute('workspace_id', $activeWorkspaceId);
                }
            });

            $modelClass::saving(static function (Model $record): ?bool {
                $activeWorkspace = WorkspaceContext::current();

                if (! $activeWorkspace instanceof Workspace) {
                    return null;
                }

                if (! $record->exists) {
                    return null;
                }

                if ((int) $record->getAttribute('workspace_id') !== 0) {
                    return null;
                }

                if (! $record->isDirty()) {
                    return null;
                }

                if (new DraftContent()->isPictureOfDraft($record, $activeWorkspace)) {
                    return null;
                }

                (new CopyOnWriteAction)->cloneForEdit($record, $activeWorkspace);

                return false;
            });

            $modelClass::deleting(static function (Model $record): ?bool {
                $activeWorkspace = WorkspaceContext::current();

                if (! $activeWorkspace instanceof Workspace) {
                    return null;
                }

                if (! $record->exists) {
                    return null;
                }

                if ((int) $record->getAttribute('workspace_id') !== 0) {
                    return null;
                }

                if (new DraftContent()->isPictureOfDraft($record, $activeWorkspace)) {
                    return null;
                }

                (new CopyOnWriteAction)->cloneForDelete($record, $activeWorkspace);

                return false;
            });

            $modelClass::resolveRelationUsing('workspace', static fn (Model $model): BelongsTo => $model->belongsTo(Workspace::class, 'workspace_id'));
            $modelClass::resolveRelationUsing('isLive', static fn (Model $model): bool => (int) $model->getAttribute('workspace_id') === 0);
            $modelClass::resolveRelationUsing('isInWorkspace', static fn (Model $model): bool => (int) $model->getAttribute('workspace_id') > 0);
        }

        return $this;
    }

    private function registerBuilderMacros(): self
    {
        Builder::macro('live', function (): Builder {
            /** @var Builder<Model> $this */
            return $this->where($this->getModel()->qualifyColumn('workspace_id'), 0);
        });

        Builder::macro('inWorkspace', function (Workspace|int $workspace): Builder {
            /** @var Builder<Model> $this */
            $workspaceId = $workspace instanceof Workspace ? $workspace->id : $workspace;

            return $this->where($this->getModel()->qualifyColumn('workspace_id'), $workspaceId);
        });

        Builder::macro('forContext', function (Workspace|int|null $workspace): Builder {
            /** @var Builder<Model> $this */
            $workspaceColumn = $this->getModel()->qualifyColumn('workspace_id');

            if ($workspace === null) {
                return $this->where($workspaceColumn, 0);
            }

            $workspaceId = $workspace instanceof Workspace ? $workspace->id : $workspace;
            $shadowedColumn = $this->getModel()->qualifyColumn('shadowed_by_workspace_id');

            return $this->where(
                static function (Builder $inner) use ($workspaceColumn, $shadowedColumn, $workspaceId): void {
                    $inner->where($workspaceColumn, $workspaceId)
                        ->orWhere(
                            static function (Builder $liveBranch) use ($workspaceColumn, $shadowedColumn, $workspaceId): void {
                                $liveBranch->where($workspaceColumn, 0)
                                    ->where($shadowedColumn, '!=', $workspaceId);
                            },
                        );
                },
            );
        });

        Builder::macro('withoutWorkspaceScope', function (): Builder {
            /** @var Builder<Model> $this */
            return $this->withoutGlobalScope(WorkspaceContextScope::class);
        });

        return $this;
    }

    private function registerMiddleware(): self
    {
        if ($this->app->bound(HttpKernel::class) && $this->app->bound(Router::class)) {
            $this->app->make(Router::class)
                ->aliasMiddleware('workspace.context', ResolveWorkspaceContext::class);
        }

        return $this;
    }

    /** A preview link's cookie shows its holder draft pages, so they never get a stored copy in place of the draft. */
    private function keepPreviewVisitorsOutOfSharedPages(): self
    {
        if ($this->app->bound(AnonymousSessionPages::class)) {
            $this->app->make(AnonymousSessionPages::class)->keepPrivateWithCookie(ResolveWorkspaceContext::COOKIE_NAME);
        }

        return $this;
    }

    private function registerEventListeners(): self
    {
        $activityModel = config('activitylog.activity_model', Activity::class);

        Event::listen(
            'eloquent.creating: ' . $activityModel,
            [StampWorkspaceOnActivity::class, 'handle'],
        );

        return $this;
    }

    private function registerFrontendRenderHooks(): self
    {
        $this->callAfterResolving(
            FrontendHookRegistrar::class,
            static function (FrontendHookRegistrar $registrar): void {
                $registrar->contribute(
                    location: RenderHookLocation::BodyEnd,
                    extension: new WorkspacePreviewPillHook,
                    owner: 'capell-app/publishing-studio',
                    key: 'workspace-preview-pill',
                    cacheSafe: false,
                );
            },
        );

        return $this;
    }
}
