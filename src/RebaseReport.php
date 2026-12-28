<?php

declare(strict_types=1);

namespace Capell\PublishingStudio;

use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceForkRevisions;
use Illuminate\Database\Eloquent\Model;

/**
 * Structured result of a {@see Rebaser::analyse()} call. Collects the set of
 * records whose live copy has drifted from what this workspace forked at.
 */
final class RebaseReport
{
    /** @var array<class-string<Model>, array<string, list<string>>> what differs, where that is known */
    private array $differences = [];

    /**
     * @param  array<class-string<Model>, array<int, string>>  $conflicts
     *                                                                     Map of model class => list of uuids that conflict.
     */
    public function __construct(
        public readonly Workspace $workspace,
        public readonly ?int $currentLiveVersionId,
        private array $conflicts,
    ) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<string>  $differs  see {@see WorkspaceForkRevisions::conflicts()}
     */
    public function addConflict(string $modelClass, string $uuid, array $differs = []): void
    {
        $this->differences[$modelClass][$uuid] = $differs;
        $this->conflicts[$modelClass] ??= [];
        if (! in_array($uuid, $this->conflicts[$modelClass], true)) {
            $this->conflicts[$modelClass][] = $uuid;
        }
    }

    /**
     * @return array<class-string<Model>, array<int, string>>
     */
    public function conflicts(): array
    {
        return $this->conflicts;
    }

    /** @return array<class-string<Model>, array<string, list<string>>> */
    public function differences(): array
    {
        return $this->differences;
    }

    public function hasConflicts(): bool
    {
        return $this->conflicts !== [];
    }

    public function isStale(): bool
    {
        return $this->currentLiveVersionId !== null
            && $this->workspace->base_version_id !== null
            && $this->workspace->base_version_id < $this->currentLiveVersionId;
    }

    public function conflictCount(): int
    {
        return array_sum(array_map(count(...), $this->conflicts));
    }
}
