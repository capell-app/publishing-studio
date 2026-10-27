<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Policies;

use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Contracts\Auth\Authenticatable;

/** Preview links share the workspace preview permission and site boundary. */
final class PreviewLinkPolicy
{
    public function __construct(private readonly WorkspacePolicy $workspaces) {}

    public function viewAny(Authenticatable $user): bool
    {
        return $this->workspaces->viewAny($user);
    }

    public function view(Authenticatable $user, PreviewLink $link): bool
    {
        $workspace = $link->workspace;

        return $workspace instanceof Workspace && $this->workspaces->preview($user, $workspace);
    }

    public function update(Authenticatable $user, PreviewLink $link): bool
    {
        return $this->view($user, $link);
    }

    public function create(Authenticatable $user): bool
    {
        // Issuance belongs to the workspace preview workflow, not resource CRUD.
        return false;
    }

    public function delete(Authenticatable $user, PreviewLink $link): bool
    {
        return false;
    }

    public function deleteAny(Authenticatable $user): bool
    {
        return false;
    }
}
