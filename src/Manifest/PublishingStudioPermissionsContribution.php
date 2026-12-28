<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Manifest;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Contracts\Extensions\DeclaresPermissions;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionPermission;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\PublishingStudio\Actions\GrantWorkspaceRoleRecordPermissionsAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Illuminate\Support\Str;

/**
 * What the default roles may do with this package from the start. Core gives each permission once and records it, so one
 * an owner takes away is never handed back.
 *
 * Editors and Administrators publish pages and articles, so they can open the queue of what waits for them. It lists
 * only what the person may publish. The workspace permissions stay with the roles this package installs.
 */
final class PublishingStudioPermissionsContribution implements DeclaresPermissions, ExtensionContribution, RegistersExtensionPermission
{
    use ResolvesShieldPermission;

    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    public function permissions(): PermissionSetData
    {
        $queue = (string) __('capell-publishing-studio::review.queue.navigation');

        return new PermissionSetData([
            new PermissionData(
                key: PublishingStudioPermission::ViewPageReviewQueuePage->value,
                label: $queue,
                group: $queue,
                defaultRoles: ['editor', 'administrator'],
            ),
            ...(InstallMode::isEmbedded() ? $this->workspacePermissions() : []),
        ]);
    }

    /**
     * In an application's own panel this package adds no roles of its own, so Capell's three stand in for them: an
     * Author for the workspace editor, an Editor for the reviewer and an Administrator for the release manager.
     *
     * @return list<PermissionData>
     */
    private function workspacePermissions(): array
    {
        $group = (string) __('capell-publishing-studio::workspace.settings.group');
        $everybody = ['author', 'editor', 'administrator'];
        $roles = [
            ...array_fill_keys(array_map(
                static fn (string $affix): string => self::permission($affix, 'Workspace'),
                GrantWorkspaceRoleRecordPermissionsAction::RECORD_PERMISSION_AFFIXES,
            ), $everybody),
            PublishingStudioPermission::SubmitWorkspaceForApproval->value => $everybody,
            PublishingStudioPermission::ViewPublishingWorkflowPage->value => $everybody,
            PublishingStudioPermission::ViewStaleDraftsPage->value => $everybody,
            PublishingStudioPermission::ApproveWorkspace->value => ['editor', 'administrator'],
            PublishingStudioPermission::PublishWorkspace->value => ['administrator'],
            PublishingStudioPermission::RollbackWorkspace->value => ['administrator'],
            PublishingStudioPermission::PublishOutsideReleaseWindow->value => ['administrator'],
            PublishingStudioPermission::ViewScheduledPublishingPage->value => ['administrator'],
        ];

        return array_map(
            static fn (string $key, array $defaultRoles): PermissionData => new PermissionData($key, Str::headline($key), $group, defaultRoles: $defaultRoles),
            array_keys($roles),
            array_values($roles),
        );
    }
}
