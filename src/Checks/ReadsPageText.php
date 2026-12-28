<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Checks;

use Capell\Core\Actions\PublicRead\ResolvePublicPageTextAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\PublishingStudio\WorkspaceContextScope;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The text of a workspace's pages for a check. A page keeps its words in its
 * translations, one for each language; the pages table holds none.
 */
trait ReadsPageText
{
    /** @return list<PageText> */
    private function pageTexts(Workspace $workspace): array
    {
        return WorkspaceContext::runWith($workspace, function () use ($workspace): array {
            $texts = [];

            $translations = Translation::query()
                ->where('workspace_id', $workspace->id)
                // Words can be drafted without their page: they then belong to the live one.
                ->with(['language', 'translatable' => static fn (Relation $page): mixed => $page->withoutGlobalScopes([WorkspaceContextScope::class])])
                ->get();
            // The pages may be of several kinds, and each kind is loaded on its own.
            $translations->pluck('translatable')
                ->filter(static fn (mixed $page): bool => $page instanceof Pageable && $page instanceof Model)
                ->groupBy(static fn (Model $page): string => $page::class)
                ->each(static fn (Collection $pages): Collection => EloquentCollection::make($pages->all())->loadMissing('site.siteDomains'));
            $languages = $translations->countBy(static fn (Translation $translation): string => $translation->translatable_type . ':' . $translation->translatable_id);

            foreach ($translations as $translation) {
                $page = $translation->translatable;

                if (! $page instanceof Pageable || ! $page instanceof Model || ! $page->site instanceof Site) {
                    continue;
                }

                $uuid = $page->getAttribute('uuid');
                $several = $languages->get($translation->translatable_type . ':' . $translation->translatable_id, 1) > 1;

                $texts[] = new PageText(
                    name: $several && $translation->language !== null ? sprintf('%s (%s)', $page->name, $translation->language->name) : $page->name,
                    reference: ['model' => class_basename($page), 'uuid' => is_string($uuid) ? $uuid : ''],
                    site: $page->site,
                    language: $translation->language,
                    html: $this->html(ResolvePublicPageTextAction::run($page, $translation)->content),
                );
            }

            return $texts;
        });
    }

    /** Text made of blocks holds its HTML in the fields of the blocks. */
    private function html(mixed $content): string
    {
        if (is_string($content) && in_array(ltrim($content)[0] ?? '', ['[', '{'], true)) {
            $content = json_decode($content, true) ?? $content;
        }

        return implode("\n", array_filter(Arr::flatten([$content]), is_string(...)));
    }
}
