<?php

declare(strict_types=1);

use Capell\PublishingStudio\Actions\PreparePublishingWorkflowScreenshotAction;
use Capell\PublishingStudio\Models\Workspace;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Workbench\App\Actions\PreparePublishingScreenshotAction;

Route::middleware(['web', 'auth'])->get(
    '/screenshot-fixtures/publishing-studio/workflow/{state}',
    static fn (string $state): RedirectResponse => redirect(app(PreparePublishingWorkflowScreenshotAction::class)->handle($state)),
);

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/publishing-studio/approval-history', static function (): View {
    app(PreparePublishingWorkflowScreenshotAction::class)->handle('approved');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return app(Factory::class)->file(__DIR__ . '/../resources/views/approval-history.blade.php', [
        'workspace' => Workspace::query()->where('slug', 'screenshot-workflow-approved')->sole(),
    ]);
});

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/publishing-studio/compare', static function (): RedirectResponse {
    app(PreparePublishingScreenshotAction::class)->handle(comparison: true);
    $workspace = Workspace::query()->where('slug', PreparePublishingScreenshotAction::COMPARE_SLUG)->sole();
    $routeKey = $workspace->getRouteKey();
    throw_unless(is_int($routeKey) || is_string($routeKey), RuntimeException::class, 'The Publishing Studio screenshot workspace route key must be scalar.');

    return redirect('/admin/publishing-studio/workspaces/' . $routeKey . '/compare');
});
