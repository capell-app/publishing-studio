<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Dashboard;

use Capell\PublishingStudio\Data\Dashboard\MergeHistoryEntryData;
use Capell\PublishingStudio\Data\Dashboard\WorkspaceMergeHistoryData;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\Dashboard\LivePages;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelData\DataCollection;

/**
 * @method static WorkspaceMergeHistoryData run(int $limit = 30)
 */
final class BuildWorkspaceMergeHistoryAction
{
    use AsFake;
    use AsObject;

    public function handle(int $limit = 30): WorkspaceMergeHistoryData
    {
        $publishingStudio = Workspace::query()->withoutGlobalScopes()
            ->where('status', WorkspaceStatusEnum::Published->value)
            ->whereNotNull('published_at')
            ->latest('published_at')
            ->limit($limit)
            ->get();

        $creatorIds = $publishingStudio
            ->filter(fn (Workspace $workspace): bool => $workspace->created_by !== null)
            ->pluck('created_by')
            ->unique();

        $creators = [];
        if ($creatorIds->isNotEmpty()) {
            $creatorClass = config('auth.providers.users.model');
            if (is_string($creatorClass)) {
                /** @var array<int, Model> $results */
                $results = $creatorClass::query()
                    ->whereIn('id', $creatorIds)
                    ->get()
                    ->keyBy('id');

                /** @var Model $creator */
                foreach ($results as $creator) {
                    $creatorName = $creator->getAttribute('name');
                    if (is_string($creatorName) && $creatorName !== '') {
                        $creators[$creator->getAttribute('id')] = $creatorName;
                    }
                }
            }
        }

        $pageCounts = LivePages::countByWorkspace(array_values($publishingStudio->map(static fn (Workspace $workspace): int => $workspace->id)->all()));
        $entries = [];

        foreach ($publishingStudio as $workspace) {
            $publishedAt = $workspace->published_at;
            $createdAt = $workspace->created_at;

            $durationOpenHours = 0;
            if ($publishedAt !== null && $createdAt !== null) {
                $durationOpenHours = (int) $createdAt->diffInHours($publishedAt);
            }

            $actorName = 'Unknown';
            if ($workspace->created_by !== null && isset($creators[$workspace->created_by])) {
                $actorName = $creators[$workspace->created_by];
            }

            $entries[] = new MergeHistoryEntryData(
                workspaceId: $workspace->id,
                name: $workspace->name,
                actorName: $actorName,
                pageCount: $pageCounts[$workspace->id] ?? 0,
                durationOpenHours: $durationOpenHours,
                publishedAt: $publishedAt !== null ? $publishedAt->toIso8601String() : '',
            );
        }

        return new WorkspaceMergeHistoryData(
            entries: MergeHistoryEntryData::collect($entries, DataCollection::class),
        );
    }
}
