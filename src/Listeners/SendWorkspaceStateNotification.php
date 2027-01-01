<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Listeners;

use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Embedded\CapellPeople;
use Capell\Core\Actions\Extensions\RunUnderPackageAdmissionAction;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\PublishingStudio\Actions\InstallWorkspaceRolesAction;
use Capell\PublishingStudio\Enums\WorkspaceTransitionEnum;
use Capell\PublishingStudio\Events\WorkspaceStateChanged;
use Capell\PublishingStudio\Notifications\WorkspaceStateNotification;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Routes {@see WorkspaceStateChanged} events to every user carrying one of
 * the recipient roles configured for that transition under
 * `capell.publishing-studio.notifications.recipients`. Recipients are deduplicated
 * across roles and the triggering actor is excluded so actors never get
 * notified about their own actions.
 */
class SendWorkspaceStateNotification
{
    public function handle(WorkspaceStateChanged $event): void
    {
        RunUnderPackageAdmissionAction::run(PublishingStudioServiceProvider::$packageName, function () use ($event): void {
            if (config('capell.publishing-studio.notifications.enabled', true) !== true) {
                return;
            }

            $recipientRoles = $this->rolesFor($event->transition);

            if ($recipientRoles === []) {
                return;
            }

            $notifiables = $this->resolveRecipients($recipientRoles, $event);

            if ($notifiables === []) {
                return;
            }

            Notification::send(
                $notifiables,
                new WorkspaceStateNotification(
                    $event->workspace,
                    $event->transition,
                    $event->actor,
                    $event->notes,
                ),
            );
        });
    }

    /** @return array<int, string> */
    private function rolesFor(string $transition): array
    {
        $roles = config(
            'capell.publishing-studio.notifications.recipients.' . $transition,
            $this->defaultRolesFor($transition),
        );

        return is_array($roles) ? array_values(array_filter($roles, is_string(...))) : [];
    }

    /** @return array<int, string> */
    private function defaultRolesFor(string $transition): array
    {
        return match ($transition) {
            WorkspaceTransitionEnum::Submitted->value => [
                InstallWorkspaceRolesAction::ROLE_REVIEWER,
                InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER,
            ],
            WorkspaceTransitionEnum::Approved->value => [
                InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER,
            ],
            WorkspaceTransitionEnum::Published->value => [
                InstallWorkspaceRolesAction::ROLE_EDITOR,
                InstallWorkspaceRolesAction::ROLE_REVIEWER,
                InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER,
            ],
            WorkspaceTransitionEnum::Rejected->value,
            WorkspaceTransitionEnum::ChangesRequested->value => [
                InstallWorkspaceRolesAction::ROLE_EDITOR,
            ],
            default => [],
        };
    }

    /**
     * @param  array<int, string>  $roleNames
     * @return array<int, Authenticatable>
     */
    private function resolveRecipients(array $roleNames, WorkspaceStateChanged $event): array
    {
        $users = [];
        $actorKey = $event->actor?->getAuthIdentifier();

        foreach (InstallMode::isEmbedded() ? $this->capellPeopleOf($event, $roleNames) : $this->holdersOnItsSites($event, $roleNames) as $user) {
            if (! $user instanceof Authenticatable) {
                continue;
            }

            $identifier = $user->getAuthIdentifier();

            if ($actorKey !== null && $identifier === $actorKey) {
                continue;
            }

            $users[(string) $identifier] = $user;
        }

        return array_values($users);
    }

    /**
     * People who hold one of the roles where the workspace's pages are, and may open the workspace there. One with
     * pages on several sites is for people with a role on every site.
     *
     * @param  array<int, string>  $roleNames
     * @return iterable<Model>
     */
    private function capellPeopleOf(WorkspaceStateChanged $event, array $roleNames): iterable
    {
        $siteIds = $this->siteIdsOf($event);

        return CapellPeople::holding($this->capellRoles($roleNames), count($siteIds) === 1 ? $siteIds[0] : null)
            ->filter(fn (Model $person): bool => $this->mayOpen($person, $event, $siteIds));
    }

    /**
     * The same in Capell's own admin: a role on another site does not make somebody a reviewer of this one.
     *
     * @param  array<int, string>  $roleNames
     * @return iterable<Model>
     */
    private function holdersOnItsSites(WorkspaceStateChanged $event, array $roleNames): iterable
    {
        $siteIds = $this->siteIdsOf($event);

        foreach ($this->holdersOf($roleNames, $siteIds) as $person) {
            if ($this->mayOpen($person, $event, $siteIds)) {
                yield $person;
            }
        }
    }

    /** @return list<int> */
    private function siteIdsOf(WorkspaceStateChanged $event): array
    {
        $left = $event->siteIds ?? [];

        return $left === [] ? $event->workspace->pageSiteIds() : $left;
    }

    /** @param  list<int>  $siteIds */
    private function mayOpen(Model $person, WorkspaceStateChanged $event, array $siteIds): bool
    {
        if (! $person instanceof Authenticatable) {
            return false;
        }

        return PermissionTeamContext::run(
            count($siteIds) === 1 ? $siteIds[0] : null,
            static fn (): bool => ($event->siteIds ?? []) === []
                ? WorkspaceAccess::actorCanUseWorkspace($person, $event->workspace)
                : WorkspaceAccess::actorWorksOnEvery($person, $siteIds),
            $person,
        );
    }

    /**
     * In an application's own panel the three workspace roles are Capell's Author, Editor and Administrator.
     *
     * @param  array<int, string>  $roleNames
     * @return list<string>
     */
    private function capellRoles(array $roleNames): array
    {
        return array_values(array_map(static fn (string $role): string => match ($role) {
            InstallWorkspaceRolesAction::ROLE_EDITOR => RolePreset::Author->value,
            InstallWorkspaceRolesAction::ROLE_REVIEWER => RolePreset::Editor->value,
            InstallWorkspaceRolesAction::ROLE_RELEASE_MANAGER => RolePreset::Administrator->value,
            default => $role,
        }, $roleNames));
    }

    /**
     * People who hold one of the roles on each of these sites, or for every site.
     *
     * @param  array<int, string>  $roleNames
     * @param  list<int>  $siteIds
     * @return iterable<Model>
     */
    private function holdersOf(array $roleNames, array $siteIds): iterable
    {
        $userModel = $this->resolveUserModel();

        if ($userModel === null) {
            return [];
        }

        $roles = Role::query()
            ->whereIn('name', $roleNames)
            ->get();

        if ($roles->isEmpty()) {
            return [];
        }

        $permissionRegistrar = resolve(PermissionRegistrar::class);
        $modelMorphKey = config('permission.column_names.model_morph_key');
        $tableName = config('permission.table_names.model_has_roles');

        if (! is_string($modelMorphKey) || ! is_string($tableName)) {
            return [];
        }

        $userIds = DB::table($tableName)
            ->whereIn($permissionRegistrar->pivotRole, $roles->pluck($roles->first()->getKeyName())->all())
            ->whereIn('model_type', $this->userMorphTypes($userModel))
            ->get([$modelMorphKey . ' as person', $permissionRegistrar->teamsKey . ' as site'])
            ->groupBy('person')
            ->filter(static fn (Collection $held): bool => $held->whereNull('site')->isNotEmpty() || collect($siteIds)->every(static fn (int $siteId): bool => $held->contains('site', $siteId)))
            ->keys()
            ->all();

        if ($userIds === []) {
            return [];
        }

        return $userModel::query()->whereKey($userIds)->get();
    }

    /**
     * @return class-string<Model>|null
     */
    private function resolveUserModel(): ?string
    {
        $userModel = config('auth.providers.users.model');

        if (! is_string($userModel) || ! is_a($userModel, Model::class, true)) {
            return null;
        }

        return $userModel;
    }

    /**
     * @param  class-string<Model>  $userModel
     * @return array<int, string>
     */
    private function userMorphTypes(string $userModel): array
    {
        /** @var Model $model */
        $model = new $userModel;

        return array_values(array_unique([
            $userModel,
            $model->getMorphClass(),
        ]));
    }
}
