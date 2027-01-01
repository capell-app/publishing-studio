# Publishing Studio reference

<!-- prettier-ignore-start -->

Developer reference for `capell-app/publishing-studio`. Start with the [README](../README.md) for what the extension does and how to install it.

## Package Details

Publishing Studio is an **Available** Capell package in the **Capell Publishing** product group. It ships as `capell-app/publishing-studio` and extends these surfaces: admin, console.

- Status: Available
- Tier: free
- Bundle: publishing
- Composer package: `capell-app/publishing-studio`
- Namespace: `Capell\PublishingStudio`
- Theme key: not applicable

## Technical Shape

### Service providers

- `Capell\PublishingStudio\Providers\MigrationMetadataServiceProvider`
- `Capell\PublishingStudio\Providers\ConsoleServiceProvider`
- `Capell\PublishingStudio\Providers\PublishingStudioServiceProvider`
- `Capell\PublishingStudio\Providers\AdminServiceProvider`

### Config files

- `packages/publishing-studio/config/publishing-studio.php`

### Migrations

- `packages/publishing-studio/database/migrations/2026_05_10_190866_01_create_preview_links_table.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_02_create_publishing-studio_table.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_03_create_versions_table.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_04_create_workspace_approvals_table.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_05_create_workspace_field_comments_table.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_06_create_workspace_review_assignments_table.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_07_seed_bootstrap_workspace_version.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_08_z_add_workspace_columns_to_core_tables.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_09_z_add_workspace_id_to_external_tables.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_10_z_add_workspace_id_to_import_sessions_table.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_11_create_publishing_revisions_table.php`
- `packages/publishing-studio/database/migrations/2026_05_10_190866_12_create_publishing_scheduler_tables.php`
- `packages/publishing-studio/database/migrations/2026_07_10_000003_add_retry_schedule_to_publishing_scheduler_events.php`
- `packages/publishing-studio/database/migrations/2026_07_12_000000_widen_preview_link_token_before_encryption.php`
- `packages/publishing-studio/database/migrations/2026_07_12_000001_protect_preview_link_tokens.php`
- `packages/publishing-studio/database/migrations/2026_07_12_000002_widen_preview_link_token_storage.php`
- `packages/publishing-studio/database/migrations/2026_09_29_120000_remove_implicit_timestamp_updates_from_publishing_studio.php`
- `packages/publishing-studio/database/migrations/2026_11_01_120000_create_workspace_fork_revisions_table.php`
- `packages/publishing-studio/database/migrations/2026_11_12_120000_grant_workspace_record_permissions_to_workspace_roles.php`
- `packages/publishing-studio/database/migrations/2026_11_14_120000_remove_workspace_review_assignments.php`
- `packages/publishing-studio/database/migrations/2026_12_03_120000_drop_stale_preview_link_token_unique_index.php`
- `packages/publishing-studio/database/migrations/2026_12_06_000001_shorten_prefixed_publishing_studio_index_names.php`
- `packages/publishing-studio/database/migrations/2026_12_12_000001_convert_publishing_studio_timestamp_columns_to_datetime.php`
- `packages/publishing-studio/database/migrations/2026_12_26_120000_create_publishing_approval_requests_table.php`
- `packages/publishing-studio/database/migrations/2026_12_30_000010_index_the_columns_publishing_studio_looks_up.php`

### Settings migrations

- `packages/publishing-studio/database/settings/2026_05_10_190867_01_add_publishing_studio_settings.php`
- `packages/publishing-studio/database/settings/2026_12_10_000001_delete_publishing_studio_single_value_settings.php`
- `packages/publishing-studio/database/settings/2026_12_10_120000_add_publishing_studio_workspaces_enabled_setting.php`
- `packages/publishing-studio/database/settings/2026_12_26_120000_add_publishing_studio_approvals_setting.php`

### Settings classes

- `PublishingStudioSettings`

### Models

- `ApprovalRequest`
- `PreviewLink`
- `PublishingRevision`
- `SchedulerDelivery`
- `SchedulerEvent`
- `SchedulerIcalToken`
- `Version`
- `Workspace`
- `WorkspaceApproval`
- `WorkspaceFieldComment`

### Filament classes

- `PublishingRevisionsHeaderAction`
- `ApprovePageReviewAction`
- `RequestPageReviewChangesAction`
- `SubmitPageForReviewAction`
- `PublishingStudioCluster`
- `AsksBeforeReplacingLiveChanges`
- `HiddenWhileWorkspacesAreOff`
- `ListsPublishBlockers`
- `ActivityTrailPage`
- `PageReviewQueuePage`
- `PublishingWorkflowPage`
- `ScheduledPublishingPage`
- `StaleDraftsPage`
- `ActivityTrailTable`
- `PageReviewQueueTable`
- `ScheduledPublishingTable`
- `StaleDraftsTable`
- `DiscardDraftsBulkAction`
- `PublishPageAction`
- `RequestReviewBulkAction`
- `ResubmitForReviewAction`
- `SaveAsDraftFormAction`
- `SendBackPageAction`
- `PageVersionHistoryPage`
- `ManagePreviewLinks`
- `PreviewLinkResource`
- `PreviewLinksTable`
- `ApproveAction`
- `CompareAction`
- `PreviewAction`
- `PublishAction`
- `RejectAction`
- `RequestChangesAction`
- `RetryMissedPublishAction`
- `RollbackAction`
- `SaveAsDraftAction`
- `ScheduleAction`
- `SchedulerMetadataAction`
- `SignOffsAction`
- `SubmitForApprovalAction`
- `UnscheduleAction`
- `ValidateAction`
- `WorkspacePeekPreviewAction`
- `CompareVersionPage`
- `ManagePublishingStudio`
- `WorkspaceForm`
- `PublishingStudioTable`
- `WorkspaceResource`
- `ScopesPublishingStudioRecordsToUser`
- `PreviewLinksRelationManager`
- `VersionsRelationManager`
- `WorkspaceApprovalsRelationManager`
- `WorkspaceFieldCommentsRelationManager`
- `WorkspacesRelationManager`
- `DefaultDashboardSettingsContributor`
- `SystemHealthSettingsContributor`
- `PublishingStudioSettingsSchema`
- `ContentSchedulerCalendarFilamentWidget`
- `ContentSchedulerOverviewFilamentWidget`
- `PageAlertsFilamentWidget`
- `PagesInWorkspacesAlertWidget`
- `WorkspaceActivityFilamentWidget`
- `WorkspaceMergeHistoryFilamentWidget`

### Livewire components

- `ApprovalNotice`
- `DiffPanel`
- `EditorialTimeline`
- `FieldCommentThread`
- `PageApprovalStatus`
- `ReleaseWorkspaceSummaryPanel`
- `WorkspaceApprovalHistory`

### Route files

- `packages/publishing-studio/routes/web.php`

### Policies

- `PreviewLinkPolicy`
- `WorkspacePolicy`

### Extension contracts

- `CountableReleaseWorkspaceItemContributor`
- `EditorialCalendarEventContributor`
- `ReleaseWorkspaceItemContributor`
- `SettlesSettingsBetweenCopies`
- `WorkspaceTableActionContributor`

### Events

- `WorkspaceEventSubscriber`
- `VersionRolledBack`
- `WorkspaceEventDispatcher`
- `WorkspaceStateChanged`

### Listeners

- `AnnounceWorkspaceTransitionToCore`
- `SendWorkspaceStateNotification`
- `StampWorkspaceOnActivity`

### Actions

- `DescribeWaitingChangesAction`
- `SendBackAction`
- `SendForReviewAction`
- `TellSenderPublishedAction`
- `BuildEditorialCalendarEventsAction`
- `BuildEditorialTimelineAction`
- `BuildPreviewLinkUrlAction`
- `BuildPublishReadinessAction`
- `BuildPublishingRevisionChangeSetAction`
- `BuildReleaseWorkspaceReadinessAction`
- `BuildReleaseWorkspaceSummaryAction`
- `BuildSchedulerIcalFeedAction`
- `BuildSchedulerRecoveryStatusAction`
- `CancelSchedulerEventAction`
- `ClearStoredPagesForPublishedRowsAction`
- `ComparePublishingRevisionAction`
- `CopyContentToDraftsAction`
- `CopyOnWriteAction`
- `CreatePageDraftWorkspaceAction`
- `CreateRecordDraftWorkspaceAction`
- `CreateSchedulerIcalTokenAction`
- `BuildContentHealthAction`
- `BuildDashboardApprovalsAction`
- `BuildDashboardWorkAction`
- `BuildMyWorkQueueAction`
- `BuildRecentlyPublishedAction`
- `BuildSiteStatsAction`
- `BuildWorkspaceActivityAction`
- `BuildWorkspaceMergeHistoryAction`
- `ScopeWorkspaceReviewQueueAction`
- `BuildActivityTrailQueryAction`
- `BuildContentSchedulerEventsAction`
- `BuildScheduledPublishingQueryAction`
- `BuildStaleDraftsQueryAction`
- `BuildVisibleContentSchedulerEventsAction`
- `BuildVisibleEditorialCalendarEventsAction`
- `DeletePageDraftAction`
- `DescribeLiveEditConflictsAction`
- `DescribeSchedulerFailureAction`
- `DescribeWorkspaceSignOffsAction`
- `DiscardDraftContentAction`
- `DiscardPublishingStudioAction`
- `EnsurePublishingStudioPermissionsAction`
- `ExecuteSchedulerEventAction`
- `ExpireWorkspacePublicVisibilityAction`
- `ExtendPreviewLinkAction`
- `GenerateWorkspacePreviewUrlAction`
- `GrantWorkspaceRoleRecordPermissionsAction`
- `InstallPublishingStudioPackageAction`
- `InstallWorkspaceRolesAction`
- `InvalidatePublishedWorkspaceFrontendCacheAction`
- `ListPublishBlockersAction`
- `ListPublishingRevisionsAction`
- `PreparePublishingWorkflowScreenshotAction`
- `ReauthorizeScheduledPublishAction`
- `ReclaimWorkspaceShadowsAction`
- `RecordPublishedPageVersionsAction`
- `RecordPublishingRevisionAction`
- `ReleaseWorkspaceShadowsAction`
- `RepairRecordCopiesAction`
- `RequestReviewBulkAction`
- `ResolveLatestPublishingRevisionAction`
- `ResolveSchedulerIcalFeedAction`
- `RetryMissedPublishAction`
- `AnchorStagedPageContentAction`
- `BuildPageReviewQueueQueryAction`
- `InstallPageReviewRolesAction`
- `ListRecordsSentForReviewAction`
- `ResolvePageReviewStatusAction`
- `RevokePreviewLinkAction`
- `RollbackPublishingReleaseAction`
- `RunDueSchedulerEventsAction`
- `SaveRecordDraftAction`
- `SendWorkspaceReviewReminderAction`
- `SetWorkspaceSchedulerMetadataAction`
- `SyncWorkspaceSchedulerEventsAction`
- `TellAboutFailedSchedulerEventAction`
- `ValidateWorkspaceSchedulerMetadataAction`
- `BuildPublishingWorkflowAttentionItemsAction`
- `BuildPublishingWorkflowCommandCenterAction`

### Data objects

- `WaitingChangeData`
- `MergeHistoryEntryData`
- `WorkspaceActivityData`
- `WorkspaceMergeData`
- `WorkspaceMergeHistoryData`
- `EditorialCalendarEventData`
- `EditorialCalendarQueryData`
- `EditorialTimelineEntryData`
- `PublishBlockerData`
- `PublishReadinessData`
- `RecordCopyRepairData`
- `ReleaseWorkspaceItemData`
- `ReleaseWorkspaceReadinessData`
- `ReleaseWorkspaceSummaryData`
- `SavedRecordDraftData`
- `ScheduledEventFailureData`
- `SchedulerEventData`
- `SchedulerIcalFeedData`
- `SchedulerRecoveryStatusData`
- `PublishingWorkflowActionData`
- `PublishingWorkflowPanelData`
- `WorkspaceSchedulerMetadataData`
- `WorkspaceSettingsData`

### Command signatures

- `capell:publishing-studio-install`
- `capell:publishing-studio:load-test`
- `capell:publishing-studio:prune`
- `capell:publishing-studio:repair-copies`

### Manifest action API

- `buildContentSchedulerEvents: Capell\PublishingStudio\Actions\DashboardReports\BuildContentSchedulerEventsAction`
- `buildEditorialCalendarEvents: Capell\PublishingStudio\Actions\BuildEditorialCalendarEventsAction`
- `buildSchedulerIcalFeed: Capell\PublishingStudio\Actions\BuildSchedulerIcalFeedAction`
- `buildVisibleContentSchedulerEvents: Capell\PublishingStudio\Actions\DashboardReports\BuildVisibleContentSchedulerEventsAction`
- `buildVisibleEditorialCalendarEvents: Capell\PublishingStudio\Actions\DashboardReports\BuildVisibleEditorialCalendarEventsAction`
- `cancelSchedulerEvent: Capell\PublishingStudio\Actions\CancelSchedulerEventAction`
- `createSchedulerIcalToken: Capell\PublishingStudio\Actions\CreateSchedulerIcalTokenAction`
- `executeSchedulerEvent: Capell\PublishingStudio\Actions\ExecuteSchedulerEventAction`
- `install: Capell\PublishingStudio\Actions\InstallPublishingStudioPackageAction`
- `runDueSchedulerEvents: Capell\PublishingStudio\Actions\RunDueSchedulerEventsAction`
- `setWorkspaceSchedulerMetadata: Capell\PublishingStudio\Actions\SetWorkspaceSchedulerMetadataAction`
- `syncWorkspaceSchedulerEvents: Capell\PublishingStudio\Actions\SyncWorkspaceSchedulerEventsAction`
- `validateWorkspaceSchedulerMetadata: Capell\PublishingStudio\Actions\ValidateWorkspaceSchedulerMetadataAction`

### Scheduled commands

- `Capell\PublishingStudio\Manifest\ScheduledPublishingJobContribution (everyMinute; manifest declared)`
- `capell:publishing-studio:prune (package registered)`

### Console command classes

- `InstallCommand`
- `LoadTestPublishingStudioCommand`
- `PruneAbandonedPublishingStudioCommand`
- `RepairRecordCopiesCommand`

### Manifest contributions

- `admin-page: Capell\PublishingStudio\Manifest\ActivityTrailPageContribution`
- `admin-page: Capell\PublishingStudio\Manifest\PageReviewQueuePageContribution`
- `admin-page: Capell\PublishingStudio\Manifest\PublishingStudioClusterContribution`
- `admin-page: Capell\PublishingStudio\Manifest\PublishingWorkflowPageContribution`
- `admin-page: Capell\PublishingStudio\Manifest\ScheduledPublishingPageContribution`
- `admin-page: Capell\PublishingStudio\Manifest\StaleDraftsPageContribution`
- `admin-resource: Capell\PublishingStudio\Manifest\PublishingStudioAdminResourcesContribution`
- `console-command: Capell\PublishingStudio\Manifest\PublishingStudioConsoleCommandsContribution`
- `dashboard-widget: Capell\PublishingStudio\Manifest\PublishingStudioDashboardFilamentWidgetsContribution`
- `health-check: Capell\PublishingStudio\Manifest\PublishingStudioHealthContribution`
- `migration: Capell\PublishingStudio\Manifest\PublishingStudioMigrationsContribution`
- `model: Capell\PublishingStudio\Manifest\PublishingStudioModelsContribution`
- `overview-stat: Capell\PublishingStudio\Manifest\ContentSchedulerOverviewStatsContribution`
- `permission: Capell\PublishingStudio\Manifest\PublishingStudioPermissionsContribution`
- `route: Capell\PublishingStudio\Manifest\PublishingStudioRoutesContribution`
- `scheduled-job: Capell\PublishingStudio\Manifest\PublishingStudioPruneScheduleContribution`
- `scheduled-job: Capell\PublishingStudio\Manifest\ScheduledPublishingJobContribution`
- `setting: Capell\PublishingStudio\Manifest\PublishingStudioSettingsContribution`
- `workflow-attention: Capell\PublishingStudio\Actions\Workflow\BuildPublishingWorkflowAttentionItemsAction`

### Health checks

- `Capell\PublishingStudio\Health\PublishingStudioHealthCheck`

### Blade views

- `packages/publishing-studio/resources/views/actions/send-for-review.blade.php`
- `packages/publishing-studio/resources/views/components/pages/publishing-studio/compare.blade.php`
- `packages/publishing-studio/resources/views/components/publishing-studio/approval-history.blade.php`
- `packages/publishing-studio/resources/views/components/publishing-studio/diff-panel.blade.php`
- `packages/publishing-studio/resources/views/components/publishing-studio/field-comment-thread.blade.php`
- `packages/publishing-studio/resources/views/components/workspace-preview-pill.blade.php`
- `packages/publishing-studio/resources/views/filament/actions/publishing-revisions.blade.php`
- `packages/publishing-studio/resources/views/filament/pages/page-review-queue.blade.php`
- `packages/publishing-studio/resources/views/filament/pages/publishing-workflow.blade.php`
- `packages/publishing-studio/resources/views/filament/resources/pages/revisions-table.blade.php`
- `packages/publishing-studio/resources/views/filament/resources/pages/version-history.blade.php`
- `packages/publishing-studio/resources/views/history-with-approvals.blade.php`
- `packages/publishing-studio/resources/views/livewire/approval-notice.blade.php`
- `packages/publishing-studio/resources/views/livewire/editorial-timeline.blade.php`
- `packages/publishing-studio/resources/views/livewire/nothing.blade.php`
- `packages/publishing-studio/resources/views/livewire/release-workspace-summary-panel.blade.php`
- `packages/publishing-studio/resources/views/preview-links/renewed.blade.php`
- `packages/publishing-studio/resources/views/widgets/content-scheduler-calendar.blade.php`
- `packages/publishing-studio/resources/views/widgets/workspace-activity.blade.php`
- `packages/publishing-studio/resources/views/widgets/workspace-merge-history.blade.php`


## Data Model

- Required tables: `preview_links`, `publishing_approval_requests`, `publishing_revisions`, `publishing_scheduler_deliveries`, `publishing_scheduler_events`, `publishing_scheduler_ical_tokens`, `versions`, `workspace_approvals`, `workspace_field_comments`, `workspace_fork_revisions`, `workspaces`.
- Models: `ApprovalRequest`, `PreviewLink`, `PublishingRevision`, `SchedulerDelivery`, `SchedulerEvent`, `SchedulerIcalToken`, `Version`, `Workspace`, `WorkspaceApproval`, `WorkspaceFieldComment`.
- Core record references in migrations: `sites via site_id`, `languages via language_id`.
- Migration files: `2026_05_10_190866_01_create_preview_links_table.php`, `2026_05_10_190866_02_create_publishing-studio_table.php`, `2026_05_10_190866_03_create_versions_table.php`, `2026_05_10_190866_04_create_workspace_approvals_table.php`, `2026_05_10_190866_05_create_workspace_field_comments_table.php`, `2026_05_10_190866_06_create_workspace_review_assignments_table.php`, `2026_05_10_190866_07_seed_bootstrap_workspace_version.php`, `2026_05_10_190866_08_z_add_workspace_columns_to_core_tables.php`, `2026_05_10_190866_09_z_add_workspace_id_to_external_tables.php`, `2026_05_10_190866_10_z_add_workspace_id_to_import_sessions_table.php`, `2026_05_10_190866_11_create_publishing_revisions_table.php`, `2026_05_10_190866_12_create_publishing_scheduler_tables.php`, `2026_07_10_000003_add_retry_schedule_to_publishing_scheduler_events.php`, `2026_07_12_000000_widen_preview_link_token_before_encryption.php`, `2026_07_12_000001_protect_preview_link_tokens.php`, `2026_07_12_000002_widen_preview_link_token_storage.php`, `2026_09_29_120000_remove_implicit_timestamp_updates_from_publishing_studio.php`, `2026_11_01_120000_create_workspace_fork_revisions_table.php`, `2026_11_12_120000_grant_workspace_record_permissions_to_workspace_roles.php`, `2026_11_14_120000_remove_workspace_review_assignments.php`, `2026_12_03_120000_drop_stale_preview_link_token_unique_index.php`, `2026_12_06_000001_shorten_prefixed_publishing_studio_index_names.php`, `2026_12_12_000001_convert_publishing_studio_timestamp_columns_to_datetime.php`, `2026_12_26_120000_create_publishing_approval_requests_table.php`, `2026_12_30_000010_index_the_columns_publishing_studio_looks_up.php`.
- Migration impact: run host migrations through the package install flow before opening package surfaces.
- Deletion/retention behaviour: migrations declare cascade-on-delete relationships and null-on-delete relationships; retention is scheduled through `capell:publishing-studio:prune` (registered by the package provider).

<!-- prettier-ignore-end -->
