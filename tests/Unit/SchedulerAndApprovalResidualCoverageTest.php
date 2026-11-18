<?php

declare(strict_types=1);

use Capell\Admin\Data\MessageData;
use Capell\Admin\Enums\AlertTypeEnum;
use Capell\Core\Enums\PublishStatusEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Jobs\ClearAuthorisedPageCacheJob;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\PublishingStudio\Enums\SchedulerEventStateEnum;
use Capell\PublishingStudio\Enums\SchedulerEventTypeEnum;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\Tables\ScheduledPublishingTable;
use Capell\PublishingStudio\Filament\Widgets\PageAlertsFilamentWidget;
use Capell\PublishingStudio\Livewire\PageApprovalStatus;
use Capell\PublishingStudio\Livewire\WorkspaceApprovalHistory;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

uses(CreatesAdminUser::class);

it('configures the scheduled publishing table columns filters actions and pagination', function (): void {
    $table = ScheduledPublishingTable::configure(publishingStudioTableForCoverage());

    expect(array_keys($table->getColumns()))->toBe([
        'title',
        'event_type_label',
        'source_type',
        'status',
        'scheduled_for',
        'description',
        'failure',
        'timezone',
    ])
        ->and(array_keys($table->getFilters()))->toBe([
            'event_type',
            'source_type',
            'state',
            'quick',
        ])
        ->and(collect($table->getRecordActions())
            ->filter(fn (mixed $action): bool => method_exists($action, 'getName'))
            ->map(fn (object $action): string => $action->getName())
            ->all())->toBe([
                'details',
                'retry',
                'cancel',
            ])
        ->and($table->hasQuery())->toBeFalse()
        ->and($table->getDataSource())->not->toBeNull()
        ->and($table->getDefaultSortColumn())->toBe('scheduled_for')
        ->and($table->getDefaultSortDirection())->toBe('asc')
        ->and($table->getPaginationPageOptions())->toBe([10, 25, 50]);
});

it('filters and sorts scheduled publishing table records from scheduler events', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-20 09:00:00', 'UTC'));

    $site = Site::factory()->create(['name' => 'Main Site']);
    $workspace = Workspace::factory()->create(['name' => 'Release Workspace']);
    $failedWorkspace = Workspace::factory()->create(['name' => 'Failed Release']);

    $scheduled = schedulerEventForCoverage(
        workspace: $workspace,
        siteId: (int) $site->getKey(),
        eventType: SchedulerEventTypeEnum::Publish,
        state: SchedulerEventStateEnum::Scheduled,
        scheduledFor: CarbonImmutable::parse('2026-05-21 10:00:00', 'UTC'),
    );
    $failed = schedulerEventForCoverage(
        workspace: $failedWorkspace,
        siteId: (int) $site->getKey(),
        eventType: SchedulerEventTypeEnum::Unpublish,
        state: SchedulerEventStateEnum::Failed,
        scheduledFor: CarbonImmutable::parse('2026-05-22 10:00:00', 'UTC'),
        failure: 'Scheduler failed',
    );
    $blocked = schedulerEventForCoverage(
        workspace: $workspace,
        siteId: (int) $site->getKey(),
        eventType: SchedulerEventTypeEnum::ReviewReminder,
        state: SchedulerEventStateEnum::SkippedEmbargo,
        scheduledFor: CarbonImmutable::parse('2026-05-23 10:00:00', 'UTC'),
    );

    $allRecords = scheduledPublishingRecords(['source_type' => ['value' => 'workspace']], 'release', 'title', 'desc');
    $failedRecords = scheduledPublishingRecords([
        'source_type' => 'workspace',
        'quick' => 'failed',
    ], null, 'scheduled_for', 'asc');
    $blockedRecords = scheduledPublishingRecords([
        'source_type' => 'workspace',
        'quick' => 'blocked',
    ], null, 'scheduled_for', 'asc');
    $unpublishRecords = scheduledPublishingRecords([
        'source_type' => 'workspace',
        'quick' => 'automatic_unpublishes',
    ], null, 'status', 'asc');
    $reviewRecords = scheduledPublishingRecords([
        'source_type' => 'workspace',
        'quick' => 'review_reminders_due',
    ], null, 'scheduled_for', 'asc');

    expect($allRecords->pluck('id')->all())->toContain('scheduler-event-' . $scheduled->id, 'scheduler-event-' . $failed->id)
        ->and($failedRecords)->toHaveCount(1)
        ->and($failedRecords->sole()['id'])->toBe('scheduler-event-' . $failed->id)
        ->and($blockedRecords)->toHaveCount(1)
        ->and($blockedRecords->sole()['id'])->toBe('scheduler-event-' . $blocked->id)
        ->and($unpublishRecords)->toHaveCount(1)
        ->and($unpublishRecords->sole()['event_type'])->toBe(SchedulerEventTypeEnum::Unpublish->value)
        ->and($reviewRecords)->toHaveCount(1)
        ->and($reviewRecords->sole()['event_type'])->toBe(SchedulerEventTypeEnum::ReviewReminder->value);
});

it('builds scheduled publishing table helper values and safe details markup', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-20 09:00:00', 'UTC'));
    $workspace = Workspace::factory()->create(['name' => 'Details Workspace']);
    $event = schedulerEventForCoverage(
        workspace: $workspace,
        siteId: null,
        eventType: SchedulerEventTypeEnum::Publish,
        state: SchedulerEventStateEnum::Scheduled,
        scheduledFor: CarbonImmutable::parse('2026-05-21 12:00:00', 'UTC'),
    );

    $table = ScheduledPublishingTable::configure(publishingStudioTableForCoverage());

    $record = [
        'id' => 'scheduler-event-' . $event->id,
        'title' => 'Details Workspace',
        'event_type_label' => '<Publish>',
        'state_label' => 'Scheduled',
        'status' => 'Scheduled',
        'scheduled_for' => CarbonImmutable::parse('2026-05-21 12:00:00', 'UTC'),
        'timezone' => 'UTC',
        'failure' => '<broken>',
    ];

    $detailsAction = publishingStudioTableActionForCoverage($table, 'details')->record($record);
    $markup = $detailsAction->getModalContent();
    throw_unless($markup instanceof HtmlString, RuntimeException::class);
    $nestedStateRecords = scheduledPublishingRecords(['source_type' => 'workspace', 'state' => ['value' => SchedulerEventStateEnum::Scheduled->value]], null, 'title', 'asc');
    $blankStateRecords = scheduledPublishingRecords(['source_type' => 'workspace', 'state' => ''], null, 'unknown', 'asc');
    $retry = publishingStudioTableActionForCoverage($table, 'retry')->record(['id' => 'page-1-publish', 'state' => SchedulerEventStateEnum::Failed->value]);

    expect($nestedStateRecords->pluck('id')->all())->toContain('scheduler-event-' . $event->id)
        ->and($blankStateRecords->pluck('id')->all())->toContain('scheduler-event-' . $event->id)
        ->and($retry->isVisible())->toBeFalse()
        ->and($markup->toHtml())->toContain('&lt;Publish&gt;')
        ->and($markup->toHtml())->toContain('&lt;broken&gt;');
});

it('runs scheduled publishing retry and cancel table actions against scheduler event records', function (): void {
    $this->actingAsAdmin();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-21 09:00:00', 'UTC'));

    $workspace = Workspace::factory()->create(['name' => 'Table Action Workspace']);
    $failedEvent = schedulerEventForCoverage(
        workspace: $workspace,
        siteId: null,
        eventType: SchedulerEventTypeEnum::Embargo,
        state: SchedulerEventStateEnum::Failed,
        scheduledFor: CarbonImmutable::parse('2026-05-21 08:00:00', 'UTC'),
        failure: 'Previous failure',
    );
    $scheduledEvent = schedulerEventForCoverage(
        workspace: $workspace,
        siteId: null,
        eventType: SchedulerEventTypeEnum::ReviewReminder,
        state: SchedulerEventStateEnum::Scheduled,
        scheduledFor: CarbonImmutable::parse('2026-05-22 08:00:00', 'UTC'),
    );

    $table = ScheduledPublishingTable::configure(publishingStudioTableForCoverage());
    $retry = publishingStudioTableActionForCoverage($table, 'retry');
    $cancel = publishingStudioTableActionForCoverage($table, 'cancel');
    $failedRecord = $failedEvent->fresh();
    $scheduledRecord = $scheduledEvent->fresh();

    expect($failedRecord)->toBeInstanceOf(SchedulerEvent::class)
        ->and($scheduledRecord)->toBeInstanceOf(SchedulerEvent::class);

    $failedRecordData = scheduledPublishingTableRecordForCoverage(publishingStudioTestInstance($failedRecord, SchedulerEvent::class));
    $scheduledRecordData = scheduledPublishingTableRecordForCoverage(publishingStudioTestInstance($scheduledRecord, SchedulerEvent::class));

    publishingStudioRunTableAction($retry, $failedRecordData);
    publishingStudioRunTableAction($cancel, $scheduledRecordData);

    expect($failedEvent->refresh()->state)->toBe(SchedulerEventStateEnum::Executed)
        ->and($failedEvent->claim_token)->toBeNull()
        ->and($scheduledEvent->refresh()->state)->toBe(SchedulerEventStateEnum::Cancelled)
        ->and($scheduledEvent->skipped_reason)->toBe('cancelled_by_editor');
});

it('renders page approval status for review and rejected workspaces', function (): void {
    $this->actingAsAdmin();

    $reviewWorkspace = Workspace::factory()->inReview()->create();
    $openWorkspace = Workspace::factory()->open()->create();
    $reviewPage = Page::factory()->create(['workspace_id' => $reviewWorkspace->id]);
    $openPage = Page::factory()->create(['workspace_id' => $openWorkspace->id]);
    $reviewer = $this->createUser();

    WorkspaceApproval::factory()
        ->workspace($reviewWorkspace)
        ->actionable($reviewer)
        ->approved()
        ->create();
    WorkspaceApproval::factory()
        ->workspace($openWorkspace)
        ->actionable($reviewer)
        ->create(['action' => WorkspaceApprovalActionEnum::Rejected]);

    $widget = new PageApprovalStatus;
    $widget->record = $reviewPage;

    $reviewView = $widget->render();

    $emptyView = (new PageApprovalStatus)->render();
    expect($reviewView->getData()['visible'])->toBeTrue()
        ->and($reviewView->getData()['title'])->toBeString()
        ->and($reviewView->getData()['approvals'])->toHaveCount(1)
        ->and($emptyView->getData()['visible'])->toBeFalse()
        ->and($emptyView->getData()['title'])->toBe('')
        ->and($emptyView->getData()['approvals'])->toHaveCount(0);

    foreach ([WorkspaceStatusEnum::Approved, WorkspaceStatusEnum::Open] as $status) {
        $workspace = Workspace::factory()->create(['status' => $status]);
        $page = Page::factory()->create(['workspace_id' => $workspace->id]);
        $statusWidget = new PageApprovalStatus;
        $statusWidget->record = $page;
        if ($status === WorkspaceStatusEnum::Open) {
            WorkspaceApproval::factory()->workspace($workspace)->actionable($reviewer)->create(['action' => WorkspaceApprovalActionEnum::ChangesRequested]);
        }

        $view = $statusWidget->render();
        expect($view->getData()['visible'])->toBeTrue()->and($view->getData()['title'])->not->toBe('');
    }

    $openWidget = new PageApprovalStatus;
    $openWidget->record = $openPage;

    $openView = $openWidget->render();

    expect($openView->getData()['visible'])->toBeTrue()
        ->and($openView->getData()['approvals']->first()->action)->toBe(WorkspaceApprovalActionEnum::Rejected);
});

it('loads workspace approval history for mounted records only', function (): void {
    $this->actingAsAdmin();

    $workspace = Workspace::factory()->create();
    $user = $this->createUser();
    WorkspaceApproval::factory()
        ->workspace($workspace)
        ->actionable($user)
        ->create(['action' => WorkspaceApprovalActionEnum::ChangesRequested]);

    $component = new WorkspaceApprovalHistory;
    $component->mount();

    $emptyApprovals = $component->render()->getData()['approvals'];

    $component->mount($workspace);
    $approvals = $component->render()->getData()['approvals'];

    expect($emptyApprovals)->toHaveCount(0)
        ->and($component->workspaceId)->toBe($workspace->id)
        ->and($approvals)->toHaveCount(1)
        ->and($approvals->first()->action)->toBe(WorkspaceApprovalActionEnum::ChangesRequested);
});

it('builds page alerts for draft cache status deleted site and canonical references', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-20 09:00:00', 'UTC'));

    $site = Site::factory()->withTranslations()->create();
    $workspace = Workspace::factory()->create(['name' => 'Launch Workspace']);
    $page = Page::factory()->site($site)->create([
        'workspace_id' => $workspace->id,
        'visible_from' => CarbonImmutable::parse('2026-05-21 09:00:00', 'UTC'),
    ]);

    PageUrl::withoutEvents(
        fn (): PageUrl => PageUrl::factory()
            ->page($page)
            ->site($site)
            ->language($site->language)
            ->state(['url' => '/draft'])
            ->create(),
    );

    Page::factory()
        ->site($site)
        ->canonicalPage($page)
        ->create();

    $site->delete();

    // Deleting a site withdraws its content, which clears the cached copies, so
    // the cached copy this alert reports is recorded after the withdrawal.
    CachedModelUrl::query()->create([
        'url' => 'https://example.test/draft',
        'url_hash' => CachedModelUrl::hashUrl('https://example.test/draft'),
        'path' => '/draft',
        'site_id' => $site->id,
        'language_id' => $site->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'cached_at' => CarbonImmutable::parse('2026-05-20 08:30:00', 'UTC'),
        'last_seen_at' => CarbonImmutable::parse('2026-05-20 08:45:00', 'UTC'),
    ]);

    $widget = pageAlertsWidgetForCoverage($page->fresh());
    $widget->mount();

    $alerts = $widget->alerts();

    $pageStatusAlert = publishingStudioTestInstance($alerts->get('pageStatus'), MessageData::class);
    $deletedSiteAlert = publishingStudioTestInstance($alerts->get('deleted_site'), MessageData::class);
    $referencedAlert = publishingStudioTestInstance($alerts->get('referenced'), MessageData::class);
    $pendingAlert = publishingStudioTestInstance($alerts->get('pending'), MessageData::class);
    $cachedAlert = publishingStudioTestInstance($alerts->get('cached'), MessageData::class);

    expect($alerts->keys()->all())->toContain('pageStatus', 'deleted_site', 'referenced', 'pending', 'cached')
        ->and($pageStatusAlert->message)->toContain('Launch Workspace')
        ->and($pageStatusAlert->type)->toBe(AlertTypeEnum::Info)
        ->and($pageStatusAlert->action)->toHaveCount(2)
        ->and($deletedSiteAlert->type)->toBe(AlertTypeEnum::Warning)
        ->and($referencedAlert->type)->toBe(AlertTypeEnum::Info)
        ->and($pendingAlert->type)->toBe(AlertTypeEnum::Warning)
        ->and($cachedAlert->type)->toBe(AlertTypeEnum::Info);
});

it('guards page alerts records and covers missing url deleted and expired branches', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-20 09:00:00', 'UTC'));

    $widgetWithoutRecord = pageAlertsWidgetForCoverage(null);

    expect($widgetWithoutRecord->alerts())->toBeEmpty();

    $expiredPage = Page::factory()->create([
        'visible_until' => CarbonImmutable::parse('2026-05-19 09:00:00', 'UTC'),
    ]);

    $expiredWidget = pageAlertsWidgetForCoverage($expiredPage->fresh());
    $expiredWidget->mount();

    $expiredAlerts = $expiredWidget->alerts();

    $deletedPage = Page::factory()->create();
    $deletedPage->delete();

    $deletedWidget = pageAlertsWidgetForCoverage($deletedPage->fresh());
    $deletedWidget->mount();

    $deletedAlerts = $deletedWidget->alerts();

    $missingUrlAlert = publishingStudioTestInstance($expiredAlerts->get('missingUrl'), MessageData::class);
    $expiredAlert = publishingStudioTestInstance($expiredAlerts->get('expired'), MessageData::class);
    $deletedAlert = publishingStudioTestInstance($deletedAlerts->get('deleted'), MessageData::class);

    expect($expiredPage->fresh()->publish_status)->toBe(PublishStatusEnum::expired)
        ->and($expiredAlerts->keys()->all())->toContain('missingUrl', 'expired')
        ->and($expiredAlerts->keys()->all())->not->toContain('pageStatus')
        ->and($missingUrlAlert->type)->toBe(AlertTypeEnum::Warning)
        ->and($expiredAlert->type)->toBe(AlertTypeEnum::Warning)
        ->and($deletedAlerts->keys()->all())->toContain('deleted', 'missingUrl')
        ->and($deletedAlert->type)->toBe(AlertTypeEnum::Warning);
});

it('reports page alert cache invalidation as queued until it executes', function (): void {
    $this->actingAsAdmin();
    Queue::fake();
    $page = Page::factory()->withTranslations()->create();
    $widget = pageAlertsWidgetForCoverage($page);
    $widget->mount();

    publishingStudioRunWidgetAction($widget->clearCacheAction());

    Queue::assertPushed(ClearAuthorisedPageCacheJob::class);
    Notification::assertNotified(Notification::make()->title(__('capell-publishing-studio::workspace.cache_clear_queued'))->info());
});

it('names the page-scoped cache action for editors and shows it only when a page can be refreshed', function (): void {
    $this->actingAsAdmin();
    $page = Page::factory()->withTranslations()->create();
    $widget = pageAlertsWidgetForCoverage($page);
    $widget->mount();

    $action = $widget->clearCacheAction();

    expect($action->getLabel())->toBe(__('capell-publishing-studio::workspace.refresh_page_for_visitors'))
        ->and($action->getLabel())->not->toContain('Clear')
        ->and($action->isVisible())->toBeTrue();
});

it('hydrates page alerts from route and record keys while running widget actions', function (): void {
    $this->actingAsAdmin();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-20 09:00:00', 'UTC'));
    Storage::fake('page_cache');

    $site = Site::factory()->withTranslations()->create();
    $siteDomain = SiteDomain::factory()->for($site)->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $page = Page::factory()->site($site)->withTranslations()->create();

    PageUrl::withoutEvents(
        fn (): PageUrl => PageUrl::factory()
            ->page($page)
            ->site($site)
            // The refresh clears the page's own addresses, so this one resolves to the cached domain.
            ->language($siteDomain->language)
            ->state(['url' => '/routed-page'])
            ->create(),
    );

    Page::factory()
        ->site($site)
        ->canonicalPage($page)
        ->create();

    Storage::disk('page_cache')->put('https.example.test/routed-page.html', 'cached page');
    CachedModelUrl::query()->create([
        'url' => 'https://example.test/routed-page',
        'url_hash' => CachedModelUrl::hashUrl('https://example.test/routed-page'),
        'path' => '/routed-page',
        'site_id' => $site->id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $site->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'cached_at' => CarbonImmutable::parse('2026-05-20 08:30:00', 'UTC'),
        'last_seen_at' => CarbonImmutable::parse('2026-05-20 08:45:00', 'UTC'),
    ]);

    request()->setRouteResolver(static fn (): object => publishingStudioRouteRecord($page));

    $routeWidget = pageAlertsWidgetForCoverage(null);
    $routeWidget->mount();

    $keyWidget = pageAlertsWidgetForCoverage(null);
    $keyWidget->recordKey = (int) $page->getKey();
    $keyWidget->hydrate();

    $keyAlerts = $keyWidget->alerts();

    publishingStudioRunWidgetAction($keyWidget->clearCacheAction());
    publishingStudioRunWidgetAction(pageAlertsWidgetForCoverage(null)->clearCacheAction());

    request()->setRouteResolver(static fn (): object => publishingStudioRouteRecord((string) $page->getKey()));

    $numericRouteWidget = pageAlertsWidgetForCoverage(null);
    $numericRouteWidget->mount();

    expect($routeWidget->recordKey)->toBe($page->getKey())
        ->and($numericRouteWidget->recordKey)->toBe($page->getKey())
        ->and($keyAlerts->keys()->all())->toContain('cached', 'referenced')
        ->and($keyWidget->viewSiteAction()->getUrl())->toContain((string) $site->getKey())
        ->and($keyWidget->viewCanonicalsAction()->isVisible())->toBeTrue()
        ->and($keyWidget->viewCanonicalsAction()->getUrl())->toContain((string) $page->getKey())
        ->and(Storage::disk('page_cache')->exists('https.example.test/routed-page.html'))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', 'https://example.test/routed-page')->exists())->toBeFalse();
});

function schedulerEventForCoverage(
    Workspace $workspace,
    ?int $siteId,
    SchedulerEventTypeEnum $eventType,
    SchedulerEventStateEnum $state,
    CarbonImmutable $scheduledFor,
    ?string $failure = null,
): SchedulerEvent {
    return SchedulerEvent::query()->create([
        'uuid' => (string) Str::uuid(),
        'event_type' => $eventType,
        'state' => $state,
        'source_type' => 'workspace',
        'source_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'site_id' => $siteId,
        'scheduled_for' => $scheduledFor,
        'display_timezone' => 'UTC',
        'idempotency_key' => (string) Str::uuid(),
        'last_failure_message' => $failure,
    ]);
}

function publishingStudioTableForCoverage(): Table
{
    $livewire = Mockery::mock(HasTable::class);
    $livewire->shouldReceive('makeFilamentTranslatableContentDriver')->andReturn(null);

    return Table::make($livewire);
}

function publishingStudioTableActionForCoverage(Table $table, string $name): Action
{
    $action = $table->getAction($name);

    expect($action)->toBeInstanceOf(Action::class);

    return publishingStudioTestInstance($action, Action::class);
}

/**
 * @param  array<string, mixed>  $record
 */
function publishingStudioRunTableAction(Action $action, array $record): void
{
    $closure = $action->getActionFunction();

    expect($closure)->not->toBeNull();

    throw_if(! $closure instanceof Closure, RuntimeException::class, 'Scheduled publishing action must define a callable action.');

    $action->evaluate($closure, ['record' => $record]);
}

function publishingStudioRunWidgetAction(Action $action): void
{
    $closure = $action->getActionFunction();

    expect($closure)->not->toBeNull();

    throw_if(! $closure instanceof Closure, RuntimeException::class, 'Publishing Studio widget action must define a callable action.');

    $action->evaluate($closure);
}

function publishingStudioRouteRecord(mixed $record): object
{
    return new readonly class($record)
    {
        public function __construct(private mixed $record) {}

        public function parameter(string $key, mixed $default = null): mixed
        {
            return $key === 'record' ? $this->record : $default;
        }
    };
}

/**
 * @return array<string, mixed>
 */
function scheduledPublishingTableRecordForCoverage(SchedulerEvent $event): array
{
    return [
        'id' => 'scheduler-event-' . $event->getKey(),
        'source_type' => $event->source_type,
        'source_id' => $event->source_id,
        'title' => $event->workspace?->name ?? 'Scheduler event',
        'event_type' => $event->event_type->value,
        'event_type_label' => $event->event_type->getLabel(),
        'event_type_color' => $event->event_type->getColor(),
        'scheduled_for' => $event->scheduled_for,
        'status' => $event->state->getLabel(),
        'description' => null,
        'record_url' => null,
        'state' => $event->state->value,
        'state_label' => $event->state->getLabel(),
        'state_color' => $event->state->getColor(),
        'site_id' => $event->site_id,
        'site_name' => null,
        'owner_id' => null,
        'owner_name' => null,
        'timezone' => $event->display_timezone,
        'failure' => $event->last_failure_message,
    ];
}

function pageAlertsWidgetForCoverage(?Page $page): PageAlertsFilamentWidget
{
    return new class($page) extends PageAlertsFilamentWidget
    {
        public function __construct(?Page $page)
        {
            $this->record = $page;
        }
    };
}

/**
 * @param  array<string, mixed>  $filters
 * @return Collection<int, array<string, mixed>>
 */
function scheduledPublishingRecords(array $filters, ?string $search, ?string $sortColumn, ?string $sortDirection): Collection
{
    $table = ScheduledPublishingTable::configure(publishingStudioTableForCoverage());
    $source = $table->getDataSource();
    throw_unless($source instanceof Closure, RuntimeException::class);

    return $table->evaluate($source, ['filters' => $filters, 'search' => $search, 'sortColumn' => $sortColumn, 'sortDirection' => $sortDirection]);
}
