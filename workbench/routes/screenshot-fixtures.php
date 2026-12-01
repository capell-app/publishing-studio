<?php

declare(strict_types=1);

use Capell\PublishingStudio\Actions\PreparePublishingWorkflowScreenshotAction;
use Capell\PublishingStudio\Models\Workspace;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Workbench\App\Actions\PreparePublishingPreviewScreenshotAction;
use Workbench\App\Actions\PreparePublishingRollbackScreenshotAction;
use Workbench\App\Actions\PreparePublishingScreenshotAction;
use Workbench\App\Filament\Pages\PublishingApprovalHistoryScreenshotPage;
use Workbench\App\Http\Middleware\RequireDisposableScreenshotEnvironment;

Route::middleware(['web', 'auth'])->get(
    '/screenshot-fixtures/publishing-studio/workflow/{state}',
    static fn (string $state): RedirectResponse => redirect(resolve(PreparePublishingWorkflowScreenshotAction::class)->handle($state)),
);

resolve(Factory::class)->addNamespace('capell-screenshot-publishing-studio', __DIR__ . '/../resources/views');
Livewire::component('capell-screenshot-publishing-approval-history', PublishingApprovalHistoryScreenshotPage::class);
$approvalPanel = Filament::getPanel('admin') ?? throw new RuntimeException('The publishing studio screenshot fixtures need the admin panel.');
// The panel's own stack and security run first, as on every admin route; the fixture guard follows.
Route::middleware([
    ...$approvalPanel->getMiddleware(),
    ...$approvalPanel->getAuthMiddleware(),
    RequireDisposableScreenshotEnvironment::class,
])->get('/screenshot-fixtures/publishing-studio/approval-history', PublishingApprovalHistoryScreenshotPage::class)
    ->name('filament.admin.pages.screenshot-fixtures.publishing-approval-history');

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/publishing-studio/compare', static function (): RedirectResponse {
    resolve(PreparePublishingScreenshotAction::class)->handle(comparison: true);
    $workspace = Workspace::query()->where('slug', PreparePublishingScreenshotAction::COMPARE_SLUG)->sole();
    $routeKey = $workspace->getRouteKey();
    throw_unless(is_int($routeKey) || is_string($routeKey), RuntimeException::class, 'The Publishing Studio screenshot workspace route key must be scalar.');

    return redirect('/admin/publishing-studio/workspaces/' . $routeKey . '/compare');
});

Route::middleware(['web', RequireDisposableScreenshotEnvironment::class, 'auth'])->get(
    '/screenshot-fixtures/publishing-studio/live-preview',
    static fn (): RedirectResponse => redirect(resolve(PreparePublishingPreviewScreenshotAction::class)->handle()),
);

Route::middleware(['web', RequireDisposableScreenshotEnvironment::class, 'auth'])->get(
    '/screenshot-fixtures/publishing-studio/rollback-restore',
    static fn (): RedirectResponse => redirect(resolve(PreparePublishingRollbackScreenshotAction::class)->handle()),
);
