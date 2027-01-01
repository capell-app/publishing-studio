<?php

declare(strict_types=1);

use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\CompareVersionPage;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\ModelNotFoundException;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('publishing-studio');

beforeEach(function (): void {
    Permission::findOrCreate('ViewAny:Workspace', 'web');
    Permission::findOrCreate('View:Workspace', 'web');

    $reviewer = User::factory()->create();
    $reviewer->givePermissionTo(['ViewAny:Workspace', 'View:Workspace']);

    test()->actingAs($reviewer);
});

it('mounts the compare page for an existing workspace and exposes the diff collection', function (): void {
    $workspace = Workspace::factory()->open()->create(['name' => 'Spring Refresh']);

    livewire(CompareVersionPage::class, ['record' => $workspace->getRouteKey()])
        ->assertSuccessful()
        ->assertSet('record.id', $workspace->id)
        ->assertSeeText('Spring Refresh');
});

it('aborts with 404 when the workspace does not exist', function (): void {
    expect(fn () => (new CompareVersionPage)->mount('999999'))->toThrow(ModelNotFoundException::class);
});

it('classifies long / multi-line strings as long text', function (): void {
    $page = new CompareVersionPage;

    expect($page->isLongText('short'))->toBeFalse()
        ->and($page->isLongText(42))->toBeFalse()
        ->and($page->isLongText("line one\nline two"))->toBeTrue()
        ->and($page->isLongText(str_repeat('x', 200)))->toBeTrue();
});

it('shows what was taken out and what was put in, marked apart', function (): void {
    $page = new CompareVersionPage;

    $html = $page->renderHtmlDiff("alpha\nbeta", "alpha\ngamma");

    expect(strip_tags($html))->toContain('beta', 'gamma')
        ->and($html)->toContain('<del', '<ins');
});
