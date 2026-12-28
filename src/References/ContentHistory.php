<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\PublishingStudio\Models\Version;
use Illuminate\Database\Eloquent\Builder;

/** What every release so far wrote down about the content of the copies it took off live. Read once, when first asked. */
final class ContentHistory
{
    /** @var array<string, array<string, array<string, list<int>>>> */
    private array $brought = [];

    /** @var array<string, array<int, array{had?: array<string, list<int>>, elsewhere?: array<string, list<int>>}>> */
    private array $left = [];

    private bool $isRead = false;

    /** Null for a copy that an older version replaced. That moved no content, so the copy still has all its own. */
    public function whenLastLive(string $modelClass, int $id, string $uuid): ?CopyContent
    {
        $this->read();
        $left = $this->left[$modelClass][$id] ?? null;

        return $left === null ? null : new CopyContent(
            had: $left['had'] ?? [],
            elsewhere: $left['elsewhere'] ?? [],
            brought: $this->brought[$modelClass][$uuid] ?? [],
        );
    }

    private function read(): void
    {
        if ($this->isRead) {
            return;
        }

        $this->isRead = true;
        $versions = Version::query()->where(static fn (Builder $query): Builder => $query
            ->where('manifest', 'like', '%' . Version::BROUGHT_WITH_DRAFT . '%')
            ->orWhere('manifest', 'like', '%' . Version::CONTENT_LEFT . '%'));

        foreach ($versions->lazyById(50) as $version) {
            /** @var array<string, array<string, array<string, list<int>>>> $broughtByClass */
            $broughtByClass = $version->contentNotes(Version::BROUGHT_WITH_DRAFT);

            foreach ($broughtByClass as $modelClass => $brought) {
                $this->brought[$modelClass] = array_merge_recursive($this->brought[$modelClass] ?? [], $brought);
            }

            /** @var array<string, array<int, array{had?: array<string, list<int>>, elsewhere?: array<string, list<int>>}>> $leftByClass */
            $leftByClass = $version->contentNotes(Version::CONTENT_LEFT);

            // The last time a copy left live is the one that counts.
            foreach ($leftByClass as $modelClass => $left) {
                $this->left[$modelClass] = $left + ($this->left[$modelClass] ?? []);
            }
        }
    }
}
