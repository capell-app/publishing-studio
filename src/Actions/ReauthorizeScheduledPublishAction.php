<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\PublishingStudio\Exceptions\ScheduledPublishAuthorizationException;
use Capell\PublishingStudio\Models\SchedulerEvent;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordSites;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\PermissionRegistrar;

/**
 * Asks again, when a planned publish is due, whether the person who planned it may still do it. Their rights count on the
 * site that the workspace is for, as if they pressed the button there, and not on the site that happens to be open: the
 * scheduler has none.
 *
 * @method static int|string|null run(SchedulerEvent $event, Workspace $workspace)
 */
final class ReauthorizeScheduledPublishAction
{
    use AsFake;
    use AsObject;

    /**
     * @return int|string|null the site to have open during the publish, or null for none
     *
     * @throws ScheduledPublishAuthorizationException when they may not publish it
     */
    public function handle(SchedulerEvent $event, Workspace $workspace): int|string|null
    {
        if ($event->actor_type === null || $event->actor_id === null) {
            return PermissionTeamContext::activeTeamId();
        }

        $actor = $event->actor;

        if (! $actor instanceof Authenticatable) {
            throw new ScheduledPublishAuthorizationException('actor_missing');
        }

        $this->assertActorIsActive($actor);

        // A queue worker keeps what each role may do in memory for as long as it runs, and somebody may have changed that since.
        resolve(PermissionRegistrar::class)->clearPermissionsCollection();

        return $this->siteToPublishOn($actor, $workspace);
    }

    private function siteToPublishOn(Authenticatable $actor, Workspace $workspace): ?int
    {
        // Rights that hold for every site are kept outside any one of them.
        $siteIds = SiteScope::isGlobalActor($actor) ? [null] : $this->siteIdsOf($workspace);

        // Somebody with one role for all sites has several of them open at once only when none is chosen. With one chosen,
        // the pages of the others do not count as theirs.
        if (count($siteIds) > 1 && $this->mayPublishOn(null, $actor, $workspace)) {
            return null;
        }

        if ($siteIds !== []) {
            throw_unless(
                array_all($siteIds, fn (?int $siteId): bool => $this->mayPublishOn($siteId, $actor, $workspace)),
                ScheduledPublishAuthorizationException::class,
                'actor_publish_permission_revoked',
            );

            return $siteIds[0];
        }

        // What is for no site in particular, such as a shared section, can be published from any site where they may
        // publish. The publisher then asks about every site that shows it.
        $assigned = resolve(UserAccess::class)->assignedSiteIds($actor, acrossAllSites: true);

        // A role can outlive its site, and nobody can press a button on a deleted one.
        foreach ([...RecordKeys::all(Site::query()->whereKey($assigned)->pluck('id')), null] as $siteId) {
            if ($this->mayPublishOn($siteId, $actor, $workspace)) {
                return $siteId;
            }
        }

        throw new ScheduledPublishAuthorizationException('actor_publish_permission_revoked');
    }

    private function mayPublishOn(?int $siteId, Authenticatable $actor, Workspace $workspace): bool
    {
        return PermissionTeamContext::run(
            $siteId,
            static fn (): bool => Gate::forUser($actor)->allows('publish', $workspace),
            $actor instanceof Model ? $actor : null,
        );
    }

    /**
     * The sites of its pages. One without a page is for the sites that its other records name.
     *
     * @return list<int>
     */
    private function siteIdsOf(Workspace $workspace): array
    {
        $siteIds = $workspace->pageSiteIds();

        if ($siteIds !== []) {
            return $siteIds;
        }

        $schema = new TableColumnCache;
        $sites = new RecordSites($schema);

        foreach (WorkspaceRegistry::modelClasses() as $modelClass) {
            $model = new $modelClass;

            if ($schema->hasColumn($model->getTable(), 'workspace_id')) {
                $sites->add($modelClass, RecordKeys::all($model->newQueryWithoutScopes()->where('workspace_id', $workspace->getKey())->pluck($model->getKeyName())));
            }
        }

        return $sites->named();
    }

    private function assertActorIsActive(Authenticatable $actor): void
    {
        if (method_exists($actor, 'isActive') && $actor->isActive() !== true) {
            throw new ScheduledPublishAuthorizationException('actor_inactive');
        }

        if (! $actor instanceof Model) {
            return;
        }

        $attributes = $actor->getAttributes();

        // As the database returns them: MySQL and SQLite have no false, but 0.
        foreach (['is_active', 'active'] as $attribute) {
            if (in_array($attributes[$attribute] ?? null, [false, 0, '0'], true)) {
                throw new ScheduledPublishAuthorizationException('actor_inactive');
            }
        }

        if (($attributes['disabled_at'] ?? null) !== null || ($attributes['deactivated_at'] ?? null) !== null) {
            throw new ScheduledPublishAuthorizationException('actor_inactive');
        }

        $status = $attributes['status'] ?? null;
        if (is_string($status) && in_array(mb_strtolower($status), ['disabled', 'inactive', 'suspended', 'blocked'], true)) {
            throw new ScheduledPublishAuthorizationException('actor_inactive');
        }
    }
}
