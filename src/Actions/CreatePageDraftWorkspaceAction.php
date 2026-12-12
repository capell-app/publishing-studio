<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Data\WorkspaceSettingsData;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

class CreatePageDraftWorkspaceAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $page, AuthenticatedUser $user): Workspace
    {
        $workspace = $this->build($page, $user);
        $workspace->save();

        return $workspace;
    }

    /**
     * The workspace, not yet saved. A workspace that holds one page's changes for
     * review needs one sign-off, as a page review does.
     */
    public function build(Page $page, AuthenticatedUser $user, ?int $requiredApprovalLevels = null): Workspace
    {
        $timestamp = now()->format('Y-m-d H:i');
        $name = sprintf('Draft: %s · %s', $page->name, $timestamp);

        $workspace = new Workspace([
            'name' => $name,
            'slug' => Str::slug($name . ' ' . Str::random(6)),
            'status' => WorkspaceStatusEnum::Open->value,
            'kind' => WorkspaceKindEnum::SinglePageDraft->value,
        ]);

        if ($requiredApprovalLevels !== null) {
            $workspace->settings = new WorkspaceSettingsData(requiredApprovalLevels: $requiredApprovalLevels);
        }

        $workspace->created_by = $user->getKey();
        $workspace->updated_by = $user->getKey();

        return $workspace;
    }
}
