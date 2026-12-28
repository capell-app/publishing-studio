<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\MigrationAssistant\Contracts\NullPageImportTargetResolver;
use Capell\MigrationAssistant\Contracts\PageImportTargetResolver;
use Capell\MigrationAssistant\Data\PageImportTargetData;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Throwable;

final class PublishingStudioPageImportTargetResolver implements PageImportTargetResolver
{
    /** @throws AuthorizationException */
    public function create(string $name): PageImportTargetData
    {
        // While workspaces are off nothing in the admin names one, so nobody would find the pages in it.
        if (! PublishingStudioSettings::workspacesEnabled()) {
            return (new NullPageImportTargetResolver)->create($name);
        }

        $person = auth()->user();

        if (! $person instanceof Authenticatable) {
            throw new AuthorizationException((string) __('capell-publishing-studio::import.person_needed'));
        }

        if (Gate::denies('create', Workspace::class)) {
            throw new AuthorizationException((string) __('capell-publishing-studio::import.person_refused', ['person' => PersonName::of($person)]));
        }

        $workspace = Workspace::query()->create([
            'name' => $name,
            'status' => WorkspaceStatusEnum::Open->value,
            'kind' => WorkspaceKindEnum::Import->value,
        ]);

        return new PageImportTargetData(
            type: 'publishing_studio_workspace',
            id: (int) $workspace->getKey(),
            label: $workspace->name,
            url: $this->workspaceUrl((int) $workspace->getKey()),
            legacyWorkspaceId: (int) $workspace->getKey(),
        );
    }

    public function resolve(ImportSession $session): PageImportTargetData
    {
        if ($session->target_type === 'live' && $session->targetContextId() === null) {
            return (new NullPageImportTargetResolver)->resolve($session);
        }

        $workspaceId = $session->target_id ?? $session->getRawOriginal('workspace_id');
        if (! is_numeric($workspaceId)) {
            return new PageImportTargetData(
                type: 'publishing_studio_workspace',
                label: is_string($session->target_label) && $session->target_label !== '' ? $session->target_label : null,
                url: is_string($session->target_url) && $session->target_url !== '' ? $session->target_url : null,
            );
        }

        $workspace = Workspace::query()->find((int) $workspaceId);

        if (! $workspace instanceof Workspace) {
            return new PageImportTargetData(
                type: 'publishing_studio_workspace',
                label: $session->target_label,
                url: $session->target_url,
            );
        }

        Gate::authorize('update', $workspace);

        return new PageImportTargetData(
            type: 'publishing_studio_workspace',
            id: (int) $workspaceId,
            label: $workspace->name,
            url: $this->workspaceUrl((int) $workspaceId) ?? $session->target_url,
            legacyWorkspaceId: (int) $workspaceId,
        );
    }

    private function workspaceUrl(int $workspaceId): ?string
    {
        try {
            return WorkspaceResource::getUrl('compare', [
                'record' => $workspaceId,
            ]);
        } catch (Throwable) {
            return null;
        }
    }
}
