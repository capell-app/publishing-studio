<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\Embedded\CapellPeople;
use Capell\Admin\Support\PanelAdmission;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\WorkspaceApprovalActionEnum;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Policies\WorkspacePolicy;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\LazyCollection;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who may sign a workspace off. Nobody signs off their own work while somebody else may do it; on a site where nobody
 * else may, the author signs it off, so that one person can still publish.
 */
final class WorkspaceApprovers
{
    /** Whether this is the person's own work: they made the workspace, or sent it for approval. */
    public static function isAuthor(Authenticatable $person, Workspace $workspace): bool
    {
        $identifier = self::text($person->getAuthIdentifier());

        if ($identifier === '') {
            return false;
        }

        if (self::text($workspace->created_by) === $identifier) {
            return true;
        }

        $submission = $workspace->approvals()
            ->where('action', WorkspaceApprovalActionEnum::Submitted->value)
            ->latest('id')
            ->first();

        return $submission instanceof WorkspaceApproval
            && $submission->actionable_type === ($person instanceof Model ? $person->getMorphClass() : $person::class)
            && self::text($submission->actionable_id) === $identifier;
    }

    /** Whether this person may approve the workspace now. */
    public static function mayApprove(?Authenticatable $person, Workspace $workspace): bool
    {
        return $person instanceof Authenticatable
            && self::roundAllows($person, $workspace)
            && Gate::forUser($person)->allows('signOff', $workspace);
    }

    /**
     * Whether the review round is waiting for this person, provided that they hold the right. A round that has the
     * sign-offs it needs waits for nobody else, so whoever gave one of them may complete it.
     */
    public static function roundAllows(Authenticatable $person, Workspace $workspace): bool
    {
        return self::hasTurnLeft($person, $workspace) && ! self::mustLeaveItToOthers($person, $workspace);
    }

    /**
     * Whether it is the person's own work and somebody else may sign it off. That does not hold for the draft of a
     * single page which this person may publish without a review: there the refusal would protect nothing.
     */
    public static function mustLeaveItToOthers(Authenticatable $person, Workspace $workspace): bool
    {
        return self::isAuthor($person, $workspace)
            && ! resolve(WorkspacePolicy::class)->publishesPageOf($person, $workspace)
            && self::holdersOfTheRight($workspace)->contains(static fn (Authenticatable $other): bool => ! self::isAuthor($other, $workspace));
    }

    /** @param  iterable<int, Authenticatable>  $people */
    public static function isAmong(?Authenticatable $person, iterable $people): bool
    {
        foreach ($people as $other) {
            if ($person instanceof Authenticatable && self::text($other->getAuthIdentifier()) === self::text($person->getAuthIdentifier())) {
                return true;
            }
        }

        return false;
    }

    /**
     * The people who may give the next sign-off: others first, and the author only when there is nobody else.
     *
     * @return Collection<int, Authenticatable&Model>
     */
    public static function next(Workspace $workspace): Collection
    {
        $holders = self::holdersOfTheRight($workspace)->collect();
        $others = $holders->reject(static fn (Authenticatable $person): bool => self::isAuthor($person, $workspace));

        return ($others->isNotEmpty() ? $others : $holders)->values();
    }

    /**
     * Everybody who holds the right, can reach the workspace and the admin, and has not signed this round yet.
     *
     * @return LazyCollection<int, Authenticatable&Model>
     */
    private static function holdersOfTheRight(Workspace $workspace): LazyCollection
    {
        $siteIds = $workspace->pageSiteIds();
        $siteId = count($siteIds) === 1 ? $siteIds[0] : null;
        $panel = Filament::getPanel(AdminPanelEntrypoint::panel(), isStrict: false);

        return LazyCollection::make(static function () use ($workspace, $siteId, $panel): iterable {
            foreach (self::candidates($workspace)?->lazyById() ?? [] as $person) {
                if ($person instanceof Authenticatable && self::maySignOff($person, $workspace, $siteId, $panel)) {
                    yield $person;
                }
            }
        });
    }

    private static function hasTurnLeft(Authenticatable $person, Workspace $workspace): bool
    {
        return $workspace->status === WorkspaceStatusEnum::InReview
            && (! $workspace->hasApprovedCurrentRound($person) || $workspace->hasEnoughSignOffs());
    }

    private static function maySignOff(Authenticatable&Model $person, Workspace $workspace, ?int $siteId, ?Panel $panel): bool
    {
        // Rights that hold for every site are kept outside any one of them.
        $team = resolve(UserAccess::class)->isGlobalAdministrator($person) ? null : $siteId;

        return PermissionTeamContext::run(
            $team,
            static fn (): bool => self::hasTurnLeft($person, $workspace)
                && Gate::forUser($person)->allows('signOff', $workspace)
                && (! $panel instanceof Panel || PanelAdmission::admits($person, $panel)),
            $person,
        );
    }

    /**
     * The accounts worth asking about. An application may have any number of accounts, so only those with a role or
     * a permission that can give the right are read.
     *
     * @return Builder<Model>|null
     */
    private static function candidates(Workspace $workspace): ?Builder
    {
        if (InstallMode::isEmbedded()) {
            return CapellPeople::query();
        }

        $userModel = config('auth.providers.users.model');

        if (! is_string($userModel) || ! is_a($userModel, Model::class, true)) {
            return null;
        }

        $user = new $userModel;
        $types = array_values(array_unique([$userModel, $user->getMorphClass()]));
        $registrar = resolve(PermissionRegistrar::class);
        $personKey = self::name('permission.column_names.model_morph_key', 'model_id');
        $roleHolders = DB::table(self::name('permission.table_names.model_has_roles', 'model_has_roles'))
            ->whereIn('model_type', $types);
        $permissionHolders = DB::table(self::name('permission.table_names.model_has_permissions', 'model_has_permissions'))
            ->whereIn('model_type', $types);

        // A single page's draft can also be signed off with the page's own permissions, whichever those are.
        if ($workspace->kind !== WorkspaceKindEnum::SinglePageDraft) {
            $right = PublishingStudioPermission::ApproveWorkspace->value;
            $roleHolders->whereIn($registrar->pivotRole, $registrar->getRoleClass()::query()
                ->where('name', self::name('capell.roles.super_admin', 'super_admin'))
                ->orWhereHas('permissions', static fn (Builder $permissions): Builder => $permissions->where('name', $right))
                ->get()
                ->modelKeys());
            $permissionHolders->whereIn($registrar->pivotPermission, $registrar->getPermissionClass()::query()->where('name', $right)->pluck('id')->all());
        }

        return $user->newQuery()->whereKey($roleHolders->pluck($personKey)
            ->merge($permissionHolders->pluck($personKey))
            ->unique()
            ->values()
            ->all());
    }

    private static function name(string $key, string $default): string
    {
        $name = config($key);

        return is_string($name) && $name !== '' ? $name : $default;
    }

    private static function text(mixed $identifier): string
    {
        return is_int($identifier) || is_string($identifier) ? (string) $identifier : '';
    }
}
