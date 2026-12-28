<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Support\MySqlKeyOrder;

/** @param list<string> $areas */
function publishLayoutAreas(Layout $layout, array $areas): Version
{
    $workspace = Workspace::factory()->create();
    WorkspaceContext::runWith($workspace, static fn (): bool => $layout->refresh()->update(['containers' => array_fill_keys($areas, ['widgets' => []])]));

    foreach (Layout::query()->withoutGlobalScopes()->pluck('id') as $id) {
        MySqlKeyOrder::store('layouts', 'containers', $id);
    }

    $workspace->refresh()->update(['status' => WorkspaceStatusEnum::Approved]);

    return resolve(Publisher::class)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true);
}

/** @return list<string> */
function liveLayoutAreas(Layout $layout): array
{
    MySqlKeyOrder::store('layouts', 'containers', $layout->getKey());

    return array_keys($layout->refresh()->containers ?? []);
}

it('keeps the order of the areas when a draft of a layout is published, rolled back and rolled forward', function (): void {
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => []]]]);

    $first = publishLayoutAreas($layout, ['sidebar', 'main', 'end', 'top']);
    expect(liveLayoutAreas($layout))->toBe(['sidebar', 'main', 'end', 'top']);

    $second = publishLayoutAreas($layout, ['top', 'sidebar', 'main', 'end']);
    expect(liveLayoutAreas($layout))->toBe(['top', 'sidebar', 'main', 'end']);

    foreach ([[$first, ['sidebar', 'main', 'end', 'top']], [$second, ['top', 'sidebar', 'main', 'end']]] as [$release, $expected]) {
        foreach (PublishingRevision::query()->pluck('id') as $id) {
            MySqlKeyOrder::store('publishing_revisions', 'before_payload', $id);
            MySqlKeyOrder::store('publishing_revisions', 'after_payload', $id);
        }

        resolve(Rollback::class)->rollbackTo($release->refresh());

        expect(liveLayoutAreas($layout))->toBe($expected);
    }
});
