<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Exceptions\RollbackRefusedException;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordSites;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use stdClass;

final class RollbackPublishingReleaseAction
{
    use AsFake;
    use AsObject;

    private const int NAMES_SHOWN = 10;

    /** The release to go back to: the revision's own, unless it is live already. */
    public static function targetFor(PublishingRevision $revision): ?Version
    {
        $release = $revision->publishedVersion;

        return $release === null || $release->published_at === null || $release->is_live ? null : $release;
    }

    /** The release that was live just before a record's first release, live now, when going back to it undoes only that. */
    public static function targetForUndo(PublishingRevision $revision): ?Version
    {
        $release = $revision->publishedVersion;

        if ($release === null || ! $release->is_live || ! self::isFirstRelease($revision)) {
            return null;
        }

        $before = self::liveBefore($release);

        return self::whyNotBack($release, $before) === null ? $before : null;
    }

    /** What to tell a person who cannot undo a live release, or null when it can be undone. */
    public static function undoRefusal(PublishingRevision $revision): ?string
    {
        $release = $revision->publishedVersion;
        $reason = $release === null ? 'first_release_final' : self::whyNotBack($release, self::liveBefore($release));

        return $reason === null ? null : (string) __('capell-publishing-studio::workspace.revisions.' . $reason);
    }

    public static function isFirstRelease(PublishingRevision $revision): bool
    {
        return PublishingRevision::query()
            ->where('revisionable_type', $revision->revisionable_type)
            ->where('revisionable_uuid', $revision->revisionable_uuid)
            ->where('id', '<', $revision->getKey())
            ->doesntExist();
    }

    /** Names the sites that change, for whoever is about to confirm. Says nothing when that is only the site they are looking at, or when there is only one. */
    public static function siteNotice(RecordSites $changed, ?int $ownSiteId = null): ?string
    {
        $sites = $changed->sites();

        return match (true) {
            $sites->where('id', '!=', $ownSiteId)->isEmpty(), Site::query()->count() < 2 => null,
            $changed->areEverySite() => (string) __('capell-publishing-studio::workspace.revisions.rollback_release_every_site'),
            default => (string) __('capell-publishing-studio::workspace.revisions.rollback_release_sites', ['sites' => $sites->implode('name', ', ')]),
        };
    }

    /** Names what was saved on the live site since its release and goes with this roll back, for whoever is about to confirm. */
    public static function savedSinceNotice(Version $target): ?string
    {
        $names = collect((new Rollback)->savedOnLiveSince($target));

        return $names->isEmpty() ? null : (string) __('capell-publishing-studio::workspace.revisions.rollback_release_saved_since', [
            'names' => $names->take(self::NAMES_SHOWN)->implode(', ') . ($names->count() > self::NAMES_SHOWN ? ' (+' . ($names->count() - self::NAMES_SHOWN) . ')' : ''),
        ]);
    }

    /**
     * @param  bool  $undo  asked for outright, so that rolling back twice never goes a release too far
     * @param  int|null  $liveWhenAsked  the release that was live when the person was told what changes
     */
    public function handle(
        PublishingRevision $revision,
        ?Authenticatable $actor = null,
        ?string $reason = null,
        bool $undo = false,
        ?int $liveWhenAsked = null,
    ): Version {
        $actor ??= Auth::user();

        if (! $actor instanceof Authenticatable
            || ! $actor instanceof Authorizable
            || ! CapellAbility::allowsFor($actor, PublishingStudioPermission::RollbackWorkspace->value)) {
            throw new AuthorizationException(__('capell-publishing-studio::workspace.revisions.rollback_release_forbidden'));
        }

        $target = $undo ? self::targetForUndo($revision) : self::targetFor($revision);

        if (! $target instanceof Version) {
            $refusal = $undo && $revision->publishedVersion?->is_live === true && self::isFirstRelease($revision) ? self::undoRefusal($revision) : null;

            throw new RollbackRefusedException($refusal ?? (string) __('capell-publishing-studio::workspace.revisions.rollback_release_unavailable'));
        }

        return (new Rollback)->rollbackTo($target, $actor, $reason, $liveWhenAsked);
    }

    /** A roll back puts another release live again and keeps a record of its own, so that record names the one that was live. */
    private static function liveBefore(Version $release): ?Version
    {
        $before = Version::query()->where('number', '<', $release->number)->whereNotNull('published_at')->orderByDesc('number')->first();

        return $before?->rollback_of_version_id === null ? $before : Version::query()->find($before->rollback_of_version_id);
    }

    /** Going back puts live what the earlier release listed, so that has to be what was live when this one was published. */
    private static function whyNotBack(Version $release, ?Version $before): ?string
    {
        if (! $before instanceof Version || array_diff(WorkspaceRegistry::modelClasses(), array_keys($before->manifest)) !== []) {
            return 'first_release_final';
        }

        $replaced = PublishingRevision::query()->toBase()
            ->where('version_id', $release->getKey())
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->whereNotNull('before_payload')
            ->get(['revisionable_type', 'before_payload->id as live_id', 'before_payload->deleted_at as deleted_at'])
            ->filter(static fn (stdClass $row): bool => in_array($row->deleted_at, [null, 'null'], true))
            ->groupBy('revisionable_type')
            ->map(static fn (Collection $rows): array => RecordKeys::all($rows->pluck('live_id')));

        foreach (WorkspaceRegistry::all() as $modelClass => $registered) {
            $listed = $before->manifestIdsFor($modelClass);
            $wasLive = array_filter($replaced->get($modelClass, []));

            if (array_diff($wasLive, $listed) !== []) {
                return 'first_release_unlisted';
            }

            // Words and addresses are left out: older versions listed some that were already off live.
            if ($registered->rule?->replacesLive === true && ! $registered->rule->belongsToAnother && array_diff($listed, $wasLive, $release->manifestIdsFor($modelClass)) !== []) {
                return 'first_release_removed';
            }
        }

        return null;
    }
}
