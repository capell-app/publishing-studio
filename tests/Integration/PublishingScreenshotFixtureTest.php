<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Workbench\App\Actions\PreparePublishingScreenshotAction;

it('prepares an idempotent editorial draft without changing the live page name', function (): void {
    User::factory()->create(['email' => 'admin@example.com']);
    $page = Page::factory()->create(['name' => 'Live studio programme']);
    $originalNames = Page::query()->where('workspace_id', 0)->pluck('name', 'id')->all();
    $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
    $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());

    try {
        $action = app(PreparePublishingScreenshotAction::class);
        $action->handle();
        $action->handle();
        $workspace = Workspace::query()->where('slug', PreparePublishingScreenshotAction::SLUG)->sole();
        expect(Page::query()->where('workspace_id', 0)->pluck('name', 'id')->all())->toBe($originalNames)
            ->and(Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->count())->toBe(1)
            ->and($page->fresh()->name)->toBe('Live studio programme');
    } finally {
        putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
        putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
    }
});
