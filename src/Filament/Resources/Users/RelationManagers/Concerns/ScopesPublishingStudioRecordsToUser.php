<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\Users\RelationManagers\Concerns;

use Capell\Admin\Support\SiteScope;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Override;

trait ScopesPublishingStudioRecordsToUser
{
    /** What somebody did with drafts is for people who may see drafts. */
    #[Override]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('viewAny', Workspace::class) && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    /**
     * Only what belongs to a draft the person who looks may see. What belongs to no draft is for people of the whole install.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected static function ofVisibleDrafts(Builder $query, string $column = 'workspace_id'): Builder
    {
        $actor = auth()->user();

        if ($actor instanceof Authenticatable && SiteScope::isGlobalActor($actor)) {
            return $query;
        }

        return $query->whereIn($column, WorkspaceAccess::scopeOpenOrPublishedVisibleTo(Workspace::query()->withoutGlobalScopes(), $actor)->select('id'));
    }

    /**
     * @return array{type: string, id: int|string|null}
     */
    protected static function userMorphKey(Model $user): array
    {
        return [
            'type' => $user->getMorphClass(),
            'id' => $user->getKey(),
        ];
    }

    /** The rows come from a query, not from a relation of the user, and the list has to be told so. */
    #[Override]
    protected function makeTable(): Table
    {
        return parent::makeTable()->query(fn (): Builder => static::scopedQueryForUser($this->getOwnerRecord()));
    }
}
