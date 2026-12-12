<?php

declare(strict_types=1);

use Capell\PublishingStudio\Actions\DashboardReports\BuildContentSchedulerEventsAction;
use Capell\PublishingStudio\Actions\SyncWorkspaceSchedulerEventsAction;
use Capell\PublishingStudio\Actions\Workflow\BuildPublishingWorkflowCommandCenterAction;
use Capell\PublishingStudio\Data\SchedulerEventData;
use Capell\PublishingStudio\Data\Workflow\PublishingWorkflowActionData;
use Capell\PublishingStudio\Data\Workflow\PublishingWorkflowPanelData;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\Workspace;
use Livewire\Livewire;

it('opens only the selected workspace when loading its generated list URL', function (bool $durable): void {
    $this->actingAsAdmin();
    $workspace = Workspace::factory()->scheduled(now()->addDay())->create(['name' => 'Campaign']);
    $others = Workspace::factory()->scheduled(now()->addDays(2))->createMany([
        ['name' => 'Campaign follow-up'],
        ['name' => 'Other workspace', 'slug' => 'campaign-archive'],
        ['name' => 'Unrelated workspace', 'description' => 'Campaign notes'],
        ['name' => 'Campaign'],
    ]);

    if ($durable) {
        SyncWorkspaceSchedulerEventsAction::run($workspace);
    }

    $event = capell_test_instance(
        BuildContentSchedulerEventsAction::run(sourceType: 'workspace')->firstWhere('sourceId', $workspace->id),
        SchedulerEventData::class,
    );
    expect($event)->not->toBeNull();
    expect($event->id)->toStartWith($durable ? 'scheduler-event-' : 'workspace-');
    expect($event->recordUrl)->not->toBeNull();
    parse_str(str($event->recordUrl)->after('?')->toString(), $query);

    Livewire::withQueryParams($query)->test(ManagePublishingStudio::class)
        ->assertSuccessful()
        ->call('loadTable')
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$workspace])
        ->assertCanNotSeeTableRecords($others)
        ->assertSet('tableFilters.id.value', (string) $workspace->id)
        ->assertSee(__('capell-admin::table.id') . ': ' . $workspace->id)
        ->call('removeTableFilter', 'id')
        ->assertCountTableRecords(5);
})->with(['legacy schedule' => false, 'durable event' => true]);

it('applies the review reminder filter when loading its generated list URL', function (): void {
    $this->actingAsAdmin();
    $reminder = Workspace::factory()->create(['name' => 'Review this campaign', 'review_reminder_at' => now()->addDay()]);
    $other = Workspace::factory()->scheduled(now()->addDay())->create(['name' => 'Publish this campaign']);
    SyncWorkspaceSchedulerEventsAction::run($reminder);

    $action = collect(BuildPublishingWorkflowCommandCenterAction::run(auth()->user()))
        ->flatMap(fn (PublishingWorkflowPanelData $panel): array => $panel->actions)
        ->firstWhere('label', __('capell-publishing-studio::workflow.actions.review_reminders'));
    throw_unless($action instanceof PublishingWorkflowActionData, LogicException::class, 'Expected a review reminder link.');
    parse_str(str($action->url)->after('?')->toString(), $query);

    $component = Livewire::withQueryParams($query)->test(ScheduledPublishingPage::class)
        ->assertSuccessful()
        ->assertSee($reminder->name)
        ->assertSet('tableFilters.quick.value', 'review_reminders_due');

    $page = $component->instance();
    throw_unless($page instanceof ScheduledPublishingPage, LogicException::class);
    expect($page->getTableRecords())->toHaveCount($action->count);
    $component->assertDontSee($other->name);
});

it('opens only draft workspaces from the command center drafting link', function (): void {
    $this->actingAsAdmin();
    $draft = Workspace::factory()->open()->createOne();
    $review = Workspace::factory()->inReview()->createOne();
    $action = collect(BuildPublishingWorkflowCommandCenterAction::run(auth()->user()))
        ->flatMap(fn (PublishingWorkflowPanelData $panel): array => $panel->actions)
        ->firstWhere('label', 'Open drafts');
    throw_unless($action instanceof PublishingWorkflowActionData, LogicException::class, 'Expected the drafting link.');
    parse_str(str($action->url)->after('?')->toString(), $query);

    Livewire::withQueryParams($query)->test(ManagePublishingStudio::class)
        ->assertSuccessful()
        ->assertSet('tableFilters.status.value', 'open')
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$draft])
        ->assertCanNotSeeTableRecords([$review]);
});
