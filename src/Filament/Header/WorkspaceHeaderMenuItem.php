<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Header;

use Capell\Admin\Contracts\AdminTools\HeaderMenuItem;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Override;

/**
 * "Published site" and the open workspaces as rows of the admin header's Tools menu. Choosing one asks the
 * WorkspaceSwitcher component, mounted at the end of the page, to switch.
 */
final class WorkspaceHeaderMenuItem implements HeaderMenuItem
{
    #[Override]
    public function key(): string
    {
        return 'published_site';
    }

    #[Override]
    public function label(): string
    {
        return __('capell-admin::workspace.switcher.live');
    }

    #[Override]
    public function render(): string
    {
        $user = Auth::user();

        if ($user === null || ! PublishingStudioSettings::workspacesEnabled() || ! WorkspaceSchema::hasWorkspaceTable() || $user->cannot('viewAny', Workspace::class)) {
            return '';
        }

        return view('capell-publishing-studio::header.workspace-rows', [
            'current' => $this->currentWorkspace(),
            'workspaces' => $this->workspaces($user),
            'manageUrl' => $this->manageUrl(),
        ])->render();
    }

    private function currentWorkspace(): ?Workspace
    {
        $workspaceId = Session::get(ResolveWorkspaceContext::SESSION_KEY);

        if (! is_int($workspaceId) && (! is_string($workspaceId) || ! ctype_digit($workspaceId))) {
            return null;
        }

        $workspace = Workspace::query()->find((int) $workspaceId);

        if (! $workspace instanceof Workspace || Gate::denies('view', $workspace)) {
            return null;
        }

        return $workspace;
    }

    /** @return Collection<int, Workspace> */
    private function workspaces(Authenticatable $user): Collection
    {
        return WorkspaceAccess::scopeVisibleTo(Workspace::query(), $user)
            ->whereIn('status', [
                WorkspaceStatusEnum::Open->value,
                WorkspaceStatusEnum::InReview->value,
                WorkspaceStatusEnum::Approved->value,
            ])
            ->orderBy('name')
            ->get();
    }

    private function manageUrl(): ?string
    {
        if (Auth::user()?->cannot('create', Workspace::class) !== false) {
            return null;
        }

        if (! Route::has(WorkspaceResource::getRouteBaseName() . '.index')) {
            return null;
        }

        return WorkspaceResource::getUrl('index');
    }
}
