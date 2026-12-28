<?php

declare(strict_types=1);

use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Spatie\LaravelSettings\Migrations\SettingsMigrator;

uses(CreatesAdminUser::class);

/** @return list<int> the sites that work with approvals after an update, which may run twice */
function sitesAfterApprovalsUpgrade(): array
{
    resolve(SettingsMigrator::class)->delete('publishing_studio.approvals');

    /** @var SettingsMigration $migration */
    $migration = require dirname(__DIR__, 3) . '/database/settings/2026_12_26_120000_add_publishing_studio_approvals_setting.php';
    $migration->up();
    $migration->up();
    app()->forgetInstance(PublishingStudioSettings::class);

    return PublishingStudioSettings::sitesWithApprovals();
}

function waitingState(Page $page, PageWorkflowStatus $status, ?string $note = null): void
{
    PageWorkflowState::query()->create(['page_uuid' => $page->uuid, 'status' => $status, 'submitted_at' => now()->subDays(2), 'requested_changes_note' => $note]);
}

it('starts with approvals off on a new install', function (): void {
    $this->setWorkspacesEnabled(false);
    Site::factory()->create();

    expect(sitesAfterApprovalsUpgrade())->toBe([]);
});

it('keeps approvals on for every site where the old switch was on', function (): void {
    $sites = Site::factory()->count(2)->create();

    expect(sitesAfterApprovalsUpgrade())->toEqualCanonicalizing($sites->modelKeys());
});

it('keeps approvals on only for a site with a page that waits for review or went back', function (PageWorkflowStatus $status): void {
    $this->setWorkspacesEnabled(false);
    $used = Page::factory()->create();
    waitingState(Page::factory()->create(), PageWorkflowStatus::Published);
    waitingState($used, $status);

    expect(sitesAfterApprovalsUpgrade())->toBe([$used->site_id]);
})->with([PageWorkflowStatus::InReview, PageWorkflowStatus::ChangesRequested]);
