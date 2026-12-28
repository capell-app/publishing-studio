<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Filament\Widgets\PageAlertsFilamentWidget;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin');
    $adminUser = $this->createUser();
    $adminUser->assignRole('super_admin');
    $this->actingAs($adminUser);
});

it('includes a draft status alert with workspace name when in a workspace', function (): void {
    $live = Page::factory()->create();
    $workspace = Workspace::factory()->create(['name' => 'Sprint 2']);
    $draft = (new CopyOnWriteAction)->cloneForEdit(
        $live->fresh()->fill(['name' => 'updated']),
        $workspace,
    );

    Livewire::test(PageAlertsFilamentWidget::class, ['record' => $draft->fresh()])
        ->assertSee('Draft in')
        ->assertSee('Sprint 2');
});

it('renders an Open workspace action on the draft alert', function (): void {
    $live = Page::factory()->create();
    $workspace = Workspace::factory()->create(['name' => 'Sprint 2']);
    $draft = (new CopyOnWriteAction)->cloneForEdit(
        $live->fresh()->fill(['name' => 'updated']),
        $workspace,
    );

    Livewire::test(PageAlertsFilamentWidget::class, ['record' => $draft->fresh()])
        ->assertSee('Open workspace');
});

it('omits cache alerts when HTML Cache is disabled despite an available cache table', function (): void {
    $page = Page::factory()->create();

    // An extension that is off removes the pages it stored before; another test may have left some.
    resolve(HtmlCacheStore::class)->deleteStoredCopies();
    CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName, false);
    $cacheQueries = [];

    DB::listen(static function (QueryExecuted $query) use (&$cacheQueries): void {
        if (str_contains($query->sql, 'cached_model_urls')) {
            $cacheQueries[] = $query->sql;
        }
    });

    Livewire::test(PageAlertsFilamentWidget::class, ['record' => $page])
        ->assertDontSee(__('capell-admin::message.page_cached_warning'));

    expect($cacheQueries)->toBe([]);
});

it('omits cache alerts when the HTML Cache table is unavailable', function (): void {
    $page = Page::factory()->create();

    Schema::dropIfExists('cached_model_urls');

    Livewire::test(PageAlertsFilamentWidget::class, ['record' => $page])
        ->assertDontSee(__('capell-admin::message.page_cached_warning'));
});
