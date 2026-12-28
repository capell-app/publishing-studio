<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\PublishingStudio\Checks\PublishCheckPipeline;
use Capell\PublishingStudio\Checks\PublishCheckResult;
use Capell\PublishingStudio\Data\PublishBlockerData;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * What would stop this workspace from going live, in words for the person who
 * publishes it. Approval, the embargo and the release window are not listed:
 * those depend on the moment, and the publish itself asks them again.
 *
 * @method static list<PublishBlockerData> run(Workspace $workspace, array<int, PublishCheckResult>|null $checkResults = null)
 */
final class ListPublishBlockersAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<int, PublishCheckResult>|null  $checkResults  what the checks found, when they have just run
     * @return list<PublishBlockerData>
     */
    public function handle(Workspace $workspace, ?array $checkResults = null): array
    {
        $blockers = [];

        foreach ($checkResults ?? resolve(PublishCheckPipeline::class)->run($workspace) as $result) {
            if ($result->isError() && ! $result->isClean()) {
                array_push($blockers, ...$this->fromCheck($workspace, $result));
            }
        }

        if ($checkResults !== null) {
            return $blockers;
        }

        foreach (resolve(Publisher::class)->detectUrlCollisions($workspace) as $collision) {
            $blockers[] = new PublishBlockerData(
                (string) __('capell-publishing-studio::scheduler.blockers.address_taken', ['url' => $collision['url']]),
                $this->pagesAt($workspace, $collision),
            );
        }

        return $blockers;
    }

    /** @return list<PublishBlockerData> */
    private function fromCheck(Workspace $workspace, PublishCheckResult $result): array
    {
        $messages = array_values($result->messages === [] ? [$result->label] : $result->messages);
        $pages = array_map(fn (array $reference): array => $this->pagesByUuid($workspace, $reference['uuid'] ?? null), array_values($result->entityRefs));

        // A check that names one page for each message says which page each is about. Otherwise the last message carries them all.
        if (count($messages) !== count($pages)) {
            $pages = [...array_fill(0, count($messages) - 1, []), array_values(array_unique(array_merge(...$pages), SORT_REGULAR))];
        }

        $blockers = array_map(
            static fn (string $message, array $about): PublishBlockerData => new PublishBlockerData($message, $about),
            $messages,
            $pages,
        );

        return $result->blocking === null ? $blockers : array_values(array_intersect_key($blockers, array_flip($result->blocking)));
    }

    /** @return list<array{name: string, url: string|null}> */
    private function pagesByUuid(Workspace $workspace, ?string $uuid): array
    {
        if ($uuid === null || $uuid === '') {
            return [];
        }

        $page = Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('uuid', $uuid)->first();

        return $page instanceof Page ? [$this->describe($page)] : [];
    }

    /**
     * @param  array{site_id: int, language_id: int, url: string}  $collision
     * @return list<array{name: string, url: string|null}>
     */
    private function pagesAt(Workspace $workspace, array $collision): array
    {
        $address = PageUrl::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->where('pageable_type', (new Page)->getMorphClass())
            ->where('site_id', $collision['site_id'])
            ->where('language_id', $collision['language_id'])
            ->where('url', $collision['url'])
            ->first();

        if (! $address instanceof PageUrl) {
            return [];
        }

        // The address of a draft copy may still name the live page, so the page is found again by what the two share.
        $uuid = Page::query()->withoutGlobalScopes()->whereKey($address->pageable_id)->value('uuid');

        return $this->pagesByUuid($workspace, is_string($uuid) ? $uuid : null);
    }

    /** @return array{name: string, url: string|null} */
    private function describe(Page $page): array
    {
        try {
            $url = GetEditPageResourceUrlAction::run($page);
        } catch (Throwable) {
            // No admin panel serves pages here, for example in a queue worker of an embedded installation.
            $url = null;
        }

        return ['name' => $page->name, 'url' => $url];
    }
}
