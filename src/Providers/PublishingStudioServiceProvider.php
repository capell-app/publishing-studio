<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Providers;

use Capell\Admin\Contracts\Extenders\PageEditExtender;
use Capell\Admin\Contracts\Extenders\PageExportExtender;
use Capell\Admin\Contracts\Extenders\PageHeaderActionExtender;
use Capell\Admin\Contracts\Extenders\PageResourcePageExtender;
use Capell\Admin\Contracts\Extenders\PageTableExtender;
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
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver;
use Capell\MigrationAssistant\Contracts\PageCollisionDetector;
use Capell\MigrationAssistant\Contracts\PageImportTargetResolver;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\EnsurePublishingStudioPermissionsAction;
use Capell\PublishingStudio\BelongsToWorkspace;
use Capell\PublishingStudio\Bridges\PublishingStudioFrontendAuthoringBridge;
use Capell\PublishingStudio\Contributors\DraftableReleaseWorkspaceItemContributor;
use Capell\PublishingStudio\Events\WorkspaceEventDispatcher;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Extenders\PageReviewHeaderActionExtender;
use Capell\PublishingStudio\Extenders\PublishingStudioPageEditExtender;
use Capell\PublishingStudio\Extenders\PublishingStudioPageExportExtender;
use Capell\PublishingStudio\Extenders\PublishingStudioPageResourcePageExtender;
use Capell\PublishingStudio\Extenders\PublishingStudioPageTableExtender;
use Capell\PublishingStudio\Http\Livewire\WorkspacePageDraftHandler;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Listeners\AnnounceWorkspaceTransitionToCore;
use Capell\PublishingStudio\Listeners\StampWorkspaceOnActivity;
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
use Capell\PublishingStudio\ReleaseWorkspaceItemRegistry;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\Support\PublishingStudioManager;
use Capell\PublishingStudio\Support\PublishingStudioMigrationAssistantContextResolver;
use Capell\PublishingStudio\Support\PublishingStudioPageImportTargetResolver;
use Capell\PublishingStudio\Support\PublishingStudioPageUrlCollisionDetector;
use Capell\PublishingStudio\Support\RenderHooks\WorkspacePreviewPillHook;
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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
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
        PublishingStudioFrontendAuthoringBridge::register($this->app);

        Event::listen(WorkspaceStateChanged::class, AnnounceWorkspaceTransitionToCore::class);

        Event::listen(DatabaseSchemaChanged::class, static function (): void {
            WorkspaceContextScope::flushWorkspaceColumnCache();
        });
        $this->registerInstalledRuntime(self::$packageName);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-publishing-studio');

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
        // Core holds page edits back for review only while this handler resolves, so it resolves to nothing
        // until workspaces and approvals are turned on.
        $this->app->singleton(WorkspacePageDraftHandler::class);
        $this->app->bind(
            'capell.workspace.page-draft-handler',
            fn (): ?WorkspacePageDraftHandler => PublishingStudioSettings::workspacesEnabled()
                ? $this->app->make(WorkspacePageDraftHandler::class)
                : null,
        );
        $this->app->singleton(MigrationAssistantContextResolver::class, PublishingStudioMigrationAssistantContextResolver::class);
        $this->app->singleton(PageImportTargetResolver::class, PublishingStudioPageImportTargetResolver::class);
        $this->app->singleton(PageCollisionDetector::class, PublishingStudioPageUrlCollisionDetector::class);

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
        $this->app->tag([PublishingStudioPageTableExtender::class], PageTableExtender::TAG);
        $this->app->tag([PublishingStudioPageEditExtender::class], PageEditExtender::TAG);
        $this->app->tag([PageReviewHeaderActionExtender::class], PageHeaderActionExtender::TAG);
        $this->app->tag([PublishingStudioPageExportExtender::class], PageExportExtender::TAG);
        $this->app->tag([PublishingStudioPageResourcePageExtender::class], PageResourcePageExtender::TAG);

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
        ]);

        return $this;
    }

    private function registerWorkspaceDraftables(): self
    {
        $simpleModels = [
            Site::class,
            SiteDomain::class,
            Blueprint::class,
            Theme::class,
            Layout::class,
            Language::class,
            Media::class,
            PageUrl::class,
            AssetAttachment::class,
        ];

        foreach ($simpleModels as $modelClass) {
            $this->registerDraftableModel($modelClass);
        }

        // Page requires a finalizeOnPublish hook to retarget PageUrl + Translation rows.
        WorkspaceRegistry::register(Page::class, finalizeOnPublish: static function (Model $draftRow): Model {
            if (! $draftRow instanceof Page) {
                return $draftRow;
            }

            if ($draftRow->uuid === null || $draftRow->uuid === '' || (int) $draftRow->workspace_id === 0) {
                return $draftRow;
            }

            $workspaceId = $draftRow->workspace_id;
            $draftPageId = (int) $draftRow->getKey();
            $morphClass = $draftRow->getMorphClass();

            $oldLiveId = Page::query()
                ->withoutGlobalScopes()
                ->where('uuid', $draftRow->uuid)
                ->where('workspace_id', 0)
                ->whereNull('deleted_at')
                ->value('id');

            if ($oldLiveId === null) {
                return $draftRow;
            }

            // A copy staged from the page editor holds its full set of web
            // addresses. A live address of the old page that one of them
            // replaces (the same address, or the canonical address in that
            // language) is removed; any other moves to the published page.
            $stagedUrls = PageUrl::query()
                ->withoutGlobalScopes()
                ->where('pageable_type', $morphClass)
                ->where('pageable_id', $draftPageId)
                ->whereIn('workspace_id', [0, $workspaceId])
                ->whereNull('deleted_at')
                ->get(['site_id', 'language_id', 'url', 'type']);

            if ($stagedUrls->isNotEmpty()) {
                $replacedUrlIds = PageUrl::query()
                    ->withoutGlobalScopes()
                    ->where('pageable_type', $morphClass)
                    ->where('pageable_id', $oldLiveId)
                    ->where('workspace_id', 0)
                    ->whereNull('deleted_at')
                    ->get(['id', 'site_id', 'language_id', 'url', 'type'])
                    ->filter(static fn (PageUrl $liveUrl): bool => $stagedUrls->contains(
                        static fn (PageUrl $stagedUrl): bool => (int) $stagedUrl->site_id === (int) $liveUrl->site_id
                            && (int) $stagedUrl->language_id === (int) $liveUrl->language_id
                            && ($stagedUrl->url === $liveUrl->url || ($stagedUrl->type === null && $liveUrl->type === null)),
                    ))
                    ->modelKeys();

                PageUrl::query()->withoutGlobalScopes()->whereKey($replacedUrlIds)->delete();
            }

            PageUrl::query()
                ->withoutGlobalScopes()
                ->where('pageable_type', $morphClass)
                ->where('pageable_id', $oldLiveId)
                ->where('workspace_id', 0)
                ->update(['pageable_id' => $draftPageId]);

            // CoW-cloned translations have translatable_id = oldLiveId (the live page id),
            // because they were cloned before the page itself was copied. Retarget them to
            // draftPageId so they point to the correct page after the workspace_id flip.
            $coveredLanguageIds = Translation::query()
                ->withoutGlobalScopes()
                ->where('translatable_type', $morphClass)
                ->where('translatable_id', $oldLiveId)
                ->where('workspace_id', $workspaceId)
                ->pluck('language_id')
                ->all();

            if ($coveredLanguageIds !== []) {
                Translation::query()
                    ->withoutGlobalScopes()
                    ->where('translatable_type', $morphClass)
                    ->where('translatable_id', $oldLiveId)
                    ->where('workspace_id', $workspaceId)
                    ->update(['translatable_id' => $draftPageId]);

                // Delete live translations that are superseded by workspace ones so the
                // unique constraint is not violated when workspace translations are flipped
                // to workspace_id = 0.
                Translation::query()
                    ->withoutGlobalScopes()
                    ->where('translatable_type', $morphClass)
                    ->where('translatable_id', $oldLiveId)
                    ->where('workspace_id', 0)
                    ->whereIn('language_id', $coveredLanguageIds)
                    ->delete();
            }

            // A copy staged from the page editor took the page's translations
            // when it was staged, marking each live one as shadowed by this
            // workspace. One of those whose language the copy no longer has was
            // removed in the copy, so it is removed here too. A translation
            // added to the page since is not marked and stays.
            $stagedLanguageIds = Translation::query()
                ->withoutGlobalScopes()
                ->where('translatable_type', $morphClass)
                ->where('translatable_id', $draftPageId)
                ->where('workspace_id', $workspaceId)
                ->whereNull('deleted_at')
                ->pluck('language_id')
                ->all();

            Translation::query()
                ->withoutGlobalScopes()
                ->where('translatable_type', $morphClass)
                ->where('translatable_id', $oldLiveId)
                ->where('workspace_id', 0)
                ->where('shadowed_by_workspace_id', $workspaceId)
                ->whereNotIn('language_id', [...$stagedLanguageIds, ...$coveredLanguageIds])
                ->delete();

            // Retarget uncovered live translations to the new page id.
            Translation::query()
                ->withoutGlobalScopes()
                ->where('translatable_type', $morphClass)
                ->where('translatable_id', $oldLiveId)
                ->where('workspace_id', 0)
                ->when(
                    $coveredLanguageIds !== [],
                    static fn (Builder $query): Builder => $query->whereNotIn('language_id', $coveredLanguageIds),
                )
                ->update(['translatable_id' => $draftPageId]);

            return $draftRow;
        });

        // Translation is registered AFTER Page so that Publisher processes Page first
        // during publish. Page's finalizeOnPublish retargets and deletes conflicting
        // live translations before Translation rows are flipped to workspace_id = 0.
        // Translations have no uuid; the unique key identifies the live row a
        // workspace translation replaces (inline-editor approvals fork only
        // the translation, not the page).
        if (! WorkspaceRegistry::isRegistered(Translation::class)) {
            WorkspaceRegistry::register(Translation::class, naturalKey: ['language_id', 'translatable_type', 'translatable_id']);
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
                $this->registerDraftableModel($modelClass);
            });

        return $this;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function registerDraftableModel(string $modelClass): void
    {
        if (WorkspaceRegistry::isRegistered($modelClass)) {
            return;
        }

        WorkspaceRegistry::register($modelClass);
    }

    private function applyBehaviorToDraftableModels(): self
    {
        foreach (WorkspaceRegistry::modelClasses() as $modelClass) {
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
