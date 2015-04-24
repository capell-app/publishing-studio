<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\Dashboard\BuildWorkspaceActivityAction;
use Capell\PublishingStudio\Data\Dashboard\WorkspaceActivityData;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Widgets\WorkspaceActivityFilamentWidget;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceReviewAssignment;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

it('scopes every activity aggregate and projection to visible workspaces', function (string $audience, string $surface): void {
    Role::findOrCreate('admin', 'web');
    Role::findOrCreate('super_admin', 'web');
    $north = Site::factory()->create();
    $south = Site::factory()->create();
    $northAdmin = $this->createUserWithRole('admin');
    $southAdmin = $this->createUserWithRole('admin');
    $globalAdmin = $this->createUserWithRole('super_admin');

    foreach ([[$northAdmin, $north], [$southAdmin, $south]] as [$admin, $site]) {
        DB::table('model_has_roles')
            ->where('model_type', $admin->getMorphClass())
            ->where('model_id', $admin->id)
            ->update(['team_id' => $site->id]);
        $admin->unsetRelation('roles');
    }

    $scenarios = [
        'North release' => [[$north->id, $north->id], $northAdmin->id],
        'South release' => [[$south->id], $southAdmin->id],
        'Mixed release' => [[$north->id, $south->id], $northAdmin->id],
        'North empty' => [[], $northAdmin->id],
        'South empty' => [[], $southAdmin->id],
        'Ownerless empty' => [[], null],
    ];

    foreach ($scenarios as $name => [$siteIds, $creatorId]) {
        foreach ([WorkspaceStatusEnum::Open, WorkspaceStatusEnum::Published] as $status) {
            $workspace = Workspace::factory()->create([
                'name' => $name,
                'status' => $status,
                'created_by' => $creatorId,
                'created_at' => now()->subDays(10),
                'published_at' => $status === WorkspaceStatusEnum::Published ? now()->subHour() : null,
            ]);

            foreach ($siteIds as $siteId) {
                Page::withoutEvents(fn (): Page => Page::factory()->create([
                    'site_id' => $siteId,
                    'workspace_id' => $workspace->id,
                ]));
            }

            if ($status === WorkspaceStatusEnum::Open) {
                foreach ([$northAdmin, $southAdmin, $globalAdmin] as $reviewer) {
                    WorkspaceReviewAssignment::query()->create([
                        'workspace_id' => $workspace->id,
                        'reviewer_type' => $reviewer->getMorphClass(),
                        'reviewer_id' => $reviewer->id,
                        'required_for' => 'publish',
                    ]);
                }
            }
        }
    }

    [$actor, $expectedNames] = match ($audience) {
        'north' => [$northAdmin, ['North release', 'North empty']],
        'south' => [$southAdmin, ['South release', 'South empty']],
        'global' => [$globalAdmin, array_keys($scenarios)],
        default => throw new InvalidArgumentException('Unknown activity audience: ' . $audience),
    };
    $this->actingAs($actor);

    if ($surface === 'widget') {
        $widget = Livewire::test(WorkspaceActivityFilamentWidget::class)->assertOk();
        foreach (array_diff(array_keys($scenarios), $expectedNames) as $hiddenName) {
            $widget->assertDontSee($hiddenName);
        }

        $widget->call('$refresh')->assertOk();
        $data = publishingStudioTestInstance($widget->get('data'), WorkspaceActivityData::class);
    } else {
        $data = BuildWorkspaceActivityAction::run($actor, mergesLimit: 10);
    }

    expect($data->pendingApprovalsCount)->toBe(count($expectedNames))
        ->and($data->stuckCount)->toBe(count($expectedNames));

    $merges = $data->recentMerges->toCollection();
    if ($surface === 'widget' && $audience === 'global') {
        expect($merges)->toHaveCount(5);
    } else {
        expect($merges->pluck('name')->all())->toEqualCanonicalizing($expectedNames);
    }

    foreach ($merges as $merge) {
        expect($merge->pageCount)->toBe(count($scenarios[$merge->name][0]));
    }

    expect(BuildWorkspaceActivityAction::run($actor, mergesLimit: 1)->recentMerges)->toHaveCount(1);
})->with(['north', 'south', 'global'])->with(['action', 'widget']);
