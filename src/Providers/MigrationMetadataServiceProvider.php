<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Providers;

use Capell\Core\Support\Migration\MigrationRootRegistry;
use Illuminate\Support\ServiceProvider;
use Override;

final class MigrationMetadataServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {

        $this->callAfterResolving(MigrationRootRegistry::class, static function (MigrationRootRegistry $registry): void {
            $registry->register('capell-app/publishing-studio', __DIR__ . '/../../database/migrations', [
                '2026_05_10_190866_01_create_preview_links_table' => 'preview_links',
                '2026_05_10_190866_02_create_publishing-studio_table' => 'workspaces',
                '2026_05_10_190866_03_create_versions_table' => 'versions',
                '2026_05_10_190866_04_create_workspace_approvals_table' => 'workspace_approvals',
                '2026_05_10_190866_05_create_workspace_field_comments_table' => 'workspace_field_comments',
                '2026_05_10_190866_06_create_workspace_review_assignments_table' => 'workspace_review_assignments',
                '2026_05_10_190866_11_create_publishing_revisions_table' => 'publishing_revisions',
                '2026_05_10_190866_12_create_publishing_scheduler_tables' => ['publishing_scheduler_events', 'publishing_scheduler_deliveries', 'publishing_scheduler_ical_tokens'],
                '2026_11_01_120000_create_workspace_fork_revisions_table' => 'workspace_fork_revisions',
                '2026_12_26_120000_create_publishing_approval_requests_table' => 'publishing_approval_requests',
            ]);
        });
    }
}
