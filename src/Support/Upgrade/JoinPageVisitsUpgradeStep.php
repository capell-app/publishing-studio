<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Upgrade;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Support\Upgrade\AbstractUpgradeStep;
use Capell\PublishingStudio\Support\PageVisits;
use Capell\PublishingStudio\Support\RecordIdentity;
use Capell\PublishingStudio\Support\TableColumnCache;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Override;

/**
 * Earlier releases left a page's visits behind on each address record that a publish took off live. This joins them,
 * once, for every page whose stored releases prove which copies are its own. Any other is left as it is.
 */
final class JoinPageVisitsUpgradeStep extends AbstractUpgradeStep
{
    public const string TAG = 'capell.upgrade-steps';

    #[Override]
    public function id(): string
    {
        return 'capell-publishing-studio.join-page-visits';
    }

    #[Override]
    public function label(): string
    {
        return (string) __('capell-publishing-studio::workspace.upgrade_join_page_visits');
    }

    #[Override]
    public function package(): string
    {
        return 'capell-app/publishing-studio';
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        if ($context->dryRun) {
            return true;
        }

        $schema = new TableColumnCache;
        $identity = new RecordIdentity($schema);
        $visits = new PageVisits($schema);

        foreach (WorkspaceRegistry::modelClasses() as $modelClass) {
            $table = (new $modelClass)->getTable();

            if (! is_a($modelClass, Pageable::class, true) || ! $schema->hasColumn($table, 'uuid') || ! $schema->hasColumn($table, 'deleted_at') || ! $schema->hasColumn($table, 'workspace_id')) {
                continue;
            }

            $this->replacedPages($modelClass, $table)->lazyById(200)->each(static function (Model $page) use ($identity, $visits): void {
                $copyIds = $identity->otherVersions($page);

                if ($copyIds !== []) {
                    $visits->follow($page, $copyIds);
                }
            });
        }

        return true;
    }

    /**
     * The live pages that took the place of another copy.
     *
     * @param  class-string<Model>  $modelClass
     * @return Builder<Model>
     */
    private function replacedPages(string $modelClass, string $table): Builder
    {
        return $modelClass::query()
            ->withoutGlobalScopes()
            ->where($table . '.workspace_id', 0)
            ->whereNull($table . '.deleted_at')
            ->whereExists(static fn (QueryBuilder $query): QueryBuilder => $query
                ->selectRaw('1')
                ->from($table . ' as replaced')
                ->whereColumn('replaced.uuid', $table . '.uuid')
                ->where('replaced.workspace_id', 0)
                ->whereNotNull('replaced.deleted_at'));
    }
}
