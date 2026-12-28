<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Contracts\PageDraftCopier;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Gives an import the same copy of a live page that the page editor makes, before the import writes to it. */
final class PublishingStudioPageDraftCopier implements PageDraftCopier
{
    public function copyFor(Page $page): ?Page
    {
        $workspace = WorkspaceContext::current();

        if (! $workspace instanceof Workspace || RecordKeys::int($page->getAttribute('workspace_id')) !== 0) {
            return null;
        }

        return DB::transaction(function () use ($page, $workspace): Page {
            $copy = (new CopyOnWriteAction)->cloneForEdit($page, $workspace);
            throw_unless($copy instanceof Page, LogicException::class, 'The draft copy of a page must be a page.');
            AnchorStagedPageContentAction::run($page, $copy, $workspace);

            return $copy->refresh();
        });
    }
}
