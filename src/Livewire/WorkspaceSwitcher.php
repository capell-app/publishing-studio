<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Livewire;

use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\Workspace;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Switches the admin between the published site and a workspace. Mounted once at the end of the page; the rows that
 * call it live in the admin header's Tools menu (WorkspaceHeaderMenuItem).
 */
class WorkspaceSwitcher extends Component
{
    public const string LAST_WORKSPACE_COOKIE = 'capell_last_workspace';

    private const int LAST_WORKSPACE_COOKIE_TTL = 60 * 24 * 30;

    #[On('capell-publishing-studio-switch-workspace')]
    public function switchTo(int $workspaceId): void
    {
        $user = Auth::user();

        abort_if($user === null, 403);

        $workspace = Workspace::query()->find($workspaceId);

        if (! $workspace instanceof Workspace) {
            return;
        }

        abort_if($user->cannot('view', $workspace), 403);

        Session::put(ResolveWorkspaceContext::SESSION_KEY, $workspace->id);

        Cookie::queue(
            self::LAST_WORKSPACE_COOKIE,
            (string) $workspace->id,
            self::LAST_WORKSPACE_COOKIE_TTL,
        );

        $this->redirect(request()->header('Referer') ?? url()->current(), navigate: false);
    }

    #[On('capell-publishing-studio-return-to-live')]
    public function returnToLive(): void
    {
        Session::forget(ResolveWorkspaceContext::SESSION_KEY);

        Cookie::queue(Cookie::forget(self::LAST_WORKSPACE_COOKIE));

        $this->redirect(request()->header('Referer') ?? url()->current(), navigate: false);
    }

    public function render(): View
    {
        return view('capell-publishing-studio::livewire.header.workspace-switcher');
    }
}
