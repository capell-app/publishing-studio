<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Actions\Redirects\CreateAutomaticRedirectAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\WorkspaceContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Moves the words and web addresses of a page, an article, an event or any
 * other page type between its copies. They are drafted row by row, so what
 * moves is decided language by language and address by address.
 */
final readonly class PageWords
{
    /**
     * @param  array<int, CarbonInterface|null>  $copiedAddresses  live addresses that the draft was given a copy of, with when each last changed
     * @return array<int, string> the address the page got on the live site after the draft was made, by language, when the
     *                            draft does not have it: {@see self::forward()} it once everything is live
     */
    public function publish(Model $draft, Model $live, array $copiedAddresses): array
    {
        $left = [];
        $workspaceId = $draft->getAttribute('workspace_id');
        $draftPageId = $draft->getKey();
        $oldLiveId = $live->getKey();
        $morphClass = $draft->getMorphClass();

        // A copy staged from the page editor holds its full set of web
        // addresses. A live address of the old page that one of them
        // replaces (the same address, or the canonical address in that
        // language) is removed, and so is one the copy had and no longer
        // has. Any other moves to the published page.
        $stagedUrls = PageUrl::query()
            ->withoutGlobalScopes()
            ->where('pageable_type', $morphClass)
            ->where('pageable_id', $draftPageId)
            ->whereIn('workspace_id', [0, $workspaceId])
            ->whereNull('deleted_at')
            ->get(['site_id', 'language_id', 'url', 'type']);

        if ($stagedUrls->isNotEmpty()) {
            $replaced = PageUrl::query()
                ->withoutGlobalScopes()
                ->where('pageable_type', $morphClass)
                ->where('pageable_id', $oldLiveId)
                ->where('workspace_id', 0)
                ->whereNull('deleted_at')
                ->get(['id', 'site_id', 'language_id', 'url', 'type'])
                ->filter(fn (PageUrl $liveUrl): bool => array_key_exists(RecordKeys::of($liveUrl), $copiedAddresses)
                    || $stagedUrls->contains(fn (PageUrl $stagedUrl): bool => $this->replaces($stagedUrl, $liveUrl)));

            $this->takeOffLive(RecordKeys::all($replaced->modelKeys()));

            // An address the draft itself changed is forwarded in the draft, or was left without a redirect on purpose.
            $madeAt = $draft->getAttribute('created_at');

            foreach ($replaced->whereNull('type') as $old) {
                $changedAt = $copiedAddresses[RecordKeys::of($old)] ?? null;
                $isNew = $changedAt === null || $madeAt === null || $changedAt > $madeAt;

                if ($isNew && $stagedUrls->doesntContain(static fn (PageUrl $new): bool => $new->url === $old->url && (int) $new->language_id === (int) $old->language_id)) {
                    $left[(int) $old->language_id] = $old->url;
                }
            }
        }

        // An address taken off live stays with the copy it was on, or deleting and restoring the page would bring it back.
        PageUrl::query()
            ->withoutGlobalScopes()
            ->where('pageable_type', $morphClass)
            ->where('pageable_id', $oldLiveId)
            ->where('workspace_id', 0)
            ->whereNull('deleted_at')
            ->update(['pageable_id' => $draftPageId]);

        // CoW-cloned translations have translatable_id = oldLiveId (the live page id),
        // because they were cloned before the page itself was copied. Retarget them to
        // draftPageId so they point to the correct page after the workspace_id flip.
        $coveredLanguageIds = Translation::query()
            ->withoutGlobalScopes()
            ->where('translatable_type', $morphClass)
            ->where('translatable_id', $oldLiveId)
            ->where('workspace_id', $workspaceId)
            ->pluck('language_id')
            ->all();

        if ($coveredLanguageIds !== []) {
            Translation::query()
                ->withoutGlobalScopes()
                ->where('translatable_type', $morphClass)
                ->where('translatable_id', $oldLiveId)
                ->where('workspace_id', $workspaceId)
                ->update(['translatable_id' => $draftPageId]);

            // Delete live translations that are superseded by workspace ones so the
            // unique constraint is not violated when workspace translations are flipped
            // to workspace_id = 0.
            Translation::query()
                ->withoutGlobalScopes()
                ->where('translatable_type', $morphClass)
                ->where('translatable_id', $oldLiveId)
                ->where('workspace_id', 0)
                ->whereIn('language_id', $coveredLanguageIds)
                ->delete();
        }

        // A copy staged from the page editor took the page's translations
        // when it was staged, marking each live one as shadowed by this
        // workspace. One of those whose language the copy no longer has was
        // removed in the copy, so it is removed here too. A translation
        // added to the page since is not marked and stays.
        $stagedLanguageIds = Translation::query()
            ->withoutGlobalScopes()
            ->where('translatable_type', $morphClass)
            ->where('translatable_id', $draftPageId)
            ->where('workspace_id', $workspaceId)
            ->whereNull('deleted_at')
            ->pluck('language_id')
            ->all();

        Translation::query()
            ->withoutGlobalScopes()
            ->where('translatable_type', $morphClass)
            ->where('translatable_id', $oldLiveId)
            ->where('workspace_id', 0)
            ->where('shadowed_by_workspace_id', $workspaceId)
            ->whereNotIn('language_id', [...$stagedLanguageIds, ...$coveredLanguageIds])
            ->delete();

        // Retarget uncovered live translations to the new page id.
        Translation::query()
            ->withoutGlobalScopes()
            ->where('translatable_type', $morphClass)
            ->where('translatable_id', $oldLiveId)
            ->where('workspace_id', 0)
            ->when(
                $coveredLanguageIds !== [],
                static fn (Builder $query): Builder => $query->whereNotIn('language_id', $coveredLanguageIds),
            )
            ->update(['translatable_id' => $draftPageId]);

        return $left;
    }

    /**
     * Sends visitors from an address the page had until now to the one it has, as Core does for every changed address. One
     * that another page has by now is left to that page.
     *
     * @param  Pageable<covariant Model>&Model  $page
     * @param  array<int, string>  $left  by language
     */
    public function forward(Pageable&Model $page, array $left): void
    {
        if ($left === [] || ! config('capell-redirects.auto_redirects.enabled', true)) {
            return;
        }

        // The page is live by now, whichever workspace the person who publishes has open.
        WorkspaceContext::runWith(null, static function () use ($page, $left): void {
            $current = $page->pageUrls()->whereNull('type')->pluck('url', 'language_id');

            foreach (Language::query()->whereKey(array_keys($left))->get() as $language) {
                $url = $current->get($language->id);

                if (is_string($url)) {
                    CreateAutomaticRedirectAction::run($page, $language, $left[$language->id], $url);
                }
            }
        });
    }

    /**
     * Hands the words and addresses the replaced copy passed on back to it.
     *
     * @param  list<int>  $otherIds  every other copy of the page
     */
    public function restore(Model $target, Model $current, Version $version, array $otherIds): void
    {
        $addresses = static fn (): Builder => PageUrl::query()
            ->withoutGlobalScopes()
            ->where('pageable_type', $target->getMorphClass())
            ->where('workspace_id', 0);
        $addresses()
            ->whereIn('pageable_id', [$current->getKey(), ...$otherIds])
            ->whereKey($version->manifestIdsFor(PageUrl::class))
            ->update(['pageable_id' => $target->getKey()]);

        // One made on the live site itself belongs to no release, so it stays with the page. Any other that is still
        // live was put there by a release the target does not know, and leaves live with the copy it is on.
        $addresses()
            ->where('pageable_id', $current->getKey())
            ->whereNull('deleted_at')
            ->whereNotIn('id', PublishingRevision::query()->where('revisionable_type', PageUrl::class)->select('revisionable_id'))
            ->update(['pageable_id' => $target->getKey()]);
        $this->takeOffLive(RecordKeys::all($addresses()->where('pageable_id', $current->getKey())->whereNull('deleted_at')->pluck('id')));

        // Only inherited translations need relinking. The target cannot take one in a language it has: newer words
        // must not collide with its own, and older versions left words live on each copy.
        $words = static fn (): Builder => Translation::query()
            ->withoutGlobalScopes()
            ->where('translatable_type', $target->getMorphClass())
            ->where('workspace_id', 0);
        $inherited = static fn (): Builder => $words()
            ->where('translatable_id', $current->getKey())
            ->whereNotIn('language_id', $words()->where('translatable_id', $target->getKey())->pluck('language_id')->all());
        $inherited()
            ->whereKey($version->manifestIdsFor(Translation::class))
            ->update(['translatable_id' => $target->getKey()]);

        // A language added on the live site itself belongs to no release, so it stays with the page.
        $inherited()
            ->whereNull('deleted_at')
            ->whereNotIn('id', PublishingRevision::query()->where('revisionable_type', Translation::class)->select('revisionable_id'))
            ->update(['translatable_id' => $target->getKey()]);
    }

    /**
     * Takes off a page that a rollback restored each address that the target release had replaced. It is there because it
     * came with the page, or because older versions listed it beside the one that replaced it.
     *
     * @param  list<int>  $otherIds  every other copy of the page
     */
    public function settleAddresses(Model $page, Version $version, array $otherIds): void
    {
        $addresses = PageUrl::query()
            ->withoutGlobalScopes()
            ->where('pageable_type', $page->getMorphClass())
            ->where('pageable_id', $page->getKey())
            ->where('workspace_id', 0)
            ->whereNull('deleted_at')
            ->get(['id', 'site_id', 'language_id', 'url', 'type']);

        $listed = $version->manifestIdsFor(PageUrl::class);
        $published = RecordKeys::all(PublishingRevision::query()
            ->where('revisionable_type', PageUrl::class)
            ->where('event_type', PublishingRevisionEventEnum::Published->value)
            ->whereIn('revisionable_id', array_intersect($addresses->modelKeys(), $listed))
            ->pluck('revisionable_id'));

        $replaced = $addresses->filter(fn (PageUrl $old): bool => $addresses->contains(function (PageUrl $new) use ($old, $listed, $published): bool {
            [$newId, $oldId] = [RecordKeys::of($new), RecordKeys::of($old)];

            if ($newId === $oldId || ! $this->replaces($new, $old)) {
                return false;
            }

            // Two different addresses can both be meant, unless a release put the newer one live over the older.
            return $new->url === $old->url
                ? [in_array($newId, $listed, true), $newId] > [in_array($oldId, $listed, true), $oldId]
                : $newId > $oldId && in_array($newId, $published, true);
        }));

        $this->takeOffLive(RecordKeys::all($replaced->modelKeys()));
        $this->handBackReplaced($page, $otherIds);
    }

    /**
     * Soft-deletes live addresses. The table allows one deleted row for an address in any one second, and a release can
     * take off two, so each takes the first second that is free, as Core does when it deletes a page.
     *
     * @param  list<int>  $ids
     */
    public function takeOffLive(array $ids): void
    {
        $table = new PageUrl()->getTable();

        foreach (DB::table($table)->whereIn('id', $ids)->where('workspace_id', 0)->whereNull('deleted_at')->orderBy('id')->get(['id', 'site_id', 'language_id', 'url']) as $address) {
            $deletedAt = Date::now()->startOfSecond();

            while (DB::table($table)->where('site_id', $address->site_id)->where('language_id', $address->language_id)->where('url', $address->url)->where('deleted_at', $deletedAt)->exists()) {
                $deletedAt = $deletedAt->addSecond();
            }

            DB::table($table)->where('id', $address->id)->update(['deleted_at' => $deletedAt, 'updated_at' => Date::now()]);
        }
    }

    /**
     * Gives each address that another one of the page replaced back to the copy before it. Older versions left them on
     * the page, where restoring the page after a delete brought both back and failed.
     *
     * @param  list<int>  $otherIds  every other copy of the page
     */
    public function handBackReplaced(Model $page, array $otherIds): int
    {
        if ($otherIds === []) {
            return 0;
        }

        $addresses = PageUrl::query()
            ->withoutGlobalScopes()
            ->where('pageable_type', $page->getMorphClass())
            ->where('pageable_id', $page->getKey())
            ->where('workspace_id', 0)
            ->orderBy('id')
            ->get(['id', 'site_id', 'language_id', 'url', 'type', 'deleted_at']);
        // The ones the page has, or had when it was deleted, are the last of their kind.
        $live = $addresses->whereNull('deleted_at');
        $current = $live->isNotEmpty() ? $live : $addresses->filter(static fn (PageUrl $address): bool => $address->deleted_at >= $page->getAttribute('deleted_at'));
        $replaced = $addresses->whereNotNull('deleted_at')
            ->filter(fn (PageUrl $old): bool => $current->contains(fn (PageUrl $new): bool => $new->id !== $old->id && ($live->isNotEmpty() || $new->id > $old->id) && $this->replaces($new, $old)))
            ->modelKeys();
        $earlierIds = array_filter($otherIds, static fn (int $id): bool => $id < RecordKeys::of($page));

        return DB::table(new PageUrl()->getTable())->whereIn('id', $replaced)->update(['pageable_id' => max($earlierIds === [] ? $otherIds : $earlierIds)]);
    }

    /** The same address, or the canonical address in that language. */
    private function replaces(PageUrl $new, PageUrl $old): bool
    {
        return (int) $new->site_id === (int) $old->site_id
            && (int) $new->language_id === (int) $old->language_id
            && ($new->url === $old->url || ($new->type === null && $old->type === null));
    }
}
