<?php

declare(strict_types=1);

use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Workbench\App\Actions\PreparePublishingScreenshotAction;

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/publishing-studio/compare', static function (): RedirectResponse {
    app(PreparePublishingScreenshotAction::class)->handle(comparison: true);
    $workspace = Workspace::query()->where('slug', PreparePublishingScreenshotAction::COMPARE_SLUG)->sole();
    $routeKey = $workspace->getRouteKey();
    throw_unless(is_int($routeKey) || is_string($routeKey), RuntimeException::class, 'The Publishing Studio screenshot workspace route key must be scalar.');

    return redirect('/admin/publishing-studio/workspaces/' . $routeKey . '/compare');
});
