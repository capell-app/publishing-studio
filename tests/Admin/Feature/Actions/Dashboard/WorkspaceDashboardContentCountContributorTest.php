<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests;

use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\Dashboard\WorkspaceDashboardContentCountContributor;
use Livewire\Livewire;

it('is registered as a dashboard content count contributor', function (): void {
    $tagged = collect(iterator_to_array(app()->tagged(DashboardContentCountContributor::TAG)));

    expect($tagged->contains(fn (object $contributor): bool => $contributor instanceof WorkspaceDashboardContentCountContributor))->toBeTrue();
});

it('counts the reviews waiting for the reviewer and links to that queue', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $site = Site::factory()->create();
    foreach (range(1, 2) as $ignored) {
        $workspace = Workspace::factory()->inReview()->create(['submitted_at' => now()->subHour()]);
        Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $workspace->id]));
    }
    $signedOff = Workspace::factory()->inReview()->create();
    Page::withoutEvents(fn () => Page::factory()->create(['site_id' => $site->id, 'workspace_id' => $signedOff->id]));
    $this->signOff($signedOff, $actor);

    $tile = (new WorkspaceDashboardContentCountContributor)->counts($actor, $site->id)[0];

    expect($tile->count)->toBe(2);

    // The list the tile opens shows exactly the workspaces it counts.
    parse_str(str($tile->url)->after('?')->toString(), $query);
    Livewire::withQueryParams($query)->test(ManagePublishingStudio::class)
        ->call('loadTable')
        ->assertCountTableRecords($tile->count);
});

it('adds no tile for someone who cannot review', function (): void {
    $actor = $this->createUser();

    expect((new WorkspaceDashboardContentCountContributor)->counts($actor, null))->toBe([]);
});
