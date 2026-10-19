<?php

declare(strict_types=1);

use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Pages\StaleDraftsPage;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

use Workbench\App\Actions\SeedAdminScreenshotFixtureAction;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

test('lists stale publishing-studio and hides fresh ones', function (): void {
    $stale = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(30),
        'name' => 'Stale campaign draft',
    ]);

    $fresh = Workspace::factory()->create([
        'status' => WorkspaceStatusEnum::Open->value,
        'updated_at' => now()->subDays(2),
        'name' => 'Fresh draft',
    ]);

    livewire(StaleDraftsPage::class)
        ->assertCanSeeTableRecords([$stale])
        ->assertCanNotSeeTableRecords([$fresh]);
});

test('uses an explicit empty state when no stale drafts remain', function (): void {
    $component = livewire(StaleDraftsPage::class)
        ->assertOk()
        ->assertCountTableRecords(0);

    $page = $component->instance();
    throw_unless($page instanceof StaleDraftsPage, RuntimeException::class, 'Expected the StaleDraftsPage component.');

    $table = $page->getTable();

    expect($table->getEmptyStateHeading())->toBe('No stale drafts found')
        ->and($table->getEmptyStateDescription())
        ->toBe('No publishing work is older than the selected threshold.');
});

test('exposes the correct slug and navigation group', function (): void {
    expect(StaleDraftsPage::getSlug())->toBe('publishing-studio/stale-drafts');
    expect(StaleDraftsPage::getNavigationGroup())
        ->toBe((string) __('capell-admin::navigation.group_workflow'))
        ->and(StaleDraftsPage::getNavigationItems()[0]->getSort())->toBe(2);
});

test('renders the owned stale screenshot workspace repeatedly without ageing fresh work', function (): void {
    $fresh = Workspace::factory()->createOne([
        'status' => WorkspaceStatusEnum::Open->value,
        'name' => 'Recent editorial work',
    ]);
    $freshAttributes = $fresh->refresh()->getAttributes();
    $variables = [
        'CAPELL_SCREENSHOT_FIXTURE' => 'record-state',
        'CAPELL_SCREENSHOT_APP_PATH' => base_path(),
    ];
    $previous = [];
    foreach ($variables as $key => $value) {
        $previous[$key] = getenv($key);
        putenv($key . '=' . $value);
    }

    try {
        $action = resolve(SeedAdminScreenshotFixtureAction::class);
        $action->handle('publishing-studio');
        $workspace = Workspace::query()->where('slug', SeedAdminScreenshotFixtureAction::WORKSPACE_SLUG)->sole();
        $attributes = $workspace->getAttributes();
        $action->handle('publishing-studio');

        expect($workspace->fresh()?->getAttributes())->toBe($attributes)
            ->and($fresh->fresh()?->getAttributes())->toBe($freshAttributes)
            ->and(Workspace::query()->where('slug', SeedAdminScreenshotFixtureAction::WORKSPACE_SLUG)->count())->toBe(1);
        livewire(StaleDraftsPage::class)
            ->assertCanSeeTableRecords([$workspace])
            ->assertCanNotSeeTableRecords([$fresh]);
    } finally {
        foreach ($previous as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }
});
