<?php

declare(strict_types=1);
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Support\ScreenshotManifest;
use Workbench\App\Actions\PreparePublishingScreenshotAction;

beforeEach(function (): void {
    $this->actingAsAdmin();
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
});

afterEach(function (): void {
    putenv('CAPELL_SCREENSHOT_FIXTURE');
    putenv('CAPELL_SCREENSHOT_APP_PATH');
});

it('opens comparison of a real draft with live content and publish checks', function (): void {
    $this->authenticatedUser()->update(['email' => 'admin@example.com']);
    Page::factory()->create(['name' => 'Live studio programme']);
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
    $response = $this->get(publishingstudioSuppressedCaptureUrl('compare-readiness'));
    $workspace = Workspace::query()->where('slug', PreparePublishingScreenshotAction::COMPARE_SLUG)->sole();
    $workspaceRouteKey = $workspace->getRouteKey();
    throw_unless(is_int($workspaceRouteKey) || is_string($workspaceRouteKey), RuntimeException::class, 'The Publishing Studio screenshot workspace route key must be scalar.');
    $response->assertRedirect('/admin/publishing-studio/workspaces/' . $workspaceRouteKey . '/compare');
    $location = $response->baseResponse->headers->get('Location');
    throw_unless(is_string($location), RuntimeException::class, 'The Publishing Studio screenshot response did not redirect to a location.');
    $html = $this->get($location);
    $html->assertOk()->assertSee('Live studio programme')->assertSee('Studio programme')->assertSee(__('capell-admin::workspace.compare.checks_heading'));
});

function publishingstudioSuppressedCaptureUrl(string $key): string
{
    return ScreenshotManifest::captureUrl(__DIR__ . '/../../docs/screenshots.json', $key);
}
