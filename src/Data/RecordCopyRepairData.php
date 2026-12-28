<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Data;

use Capell\PublishingStudio\Actions\RepairRecordCopiesAction;

/** What {@see RepairRecordCopiesAction} changed, and what it could not tell and left alone. */
final class RecordCopyRepairData
{
    /** Records that shared another's identity, or had none, and now have their own. */
    public int $identified = 0;

    /** Second live copies of one record, taken off live. */
    public int $takenOffLive = 0;

    /** Links that pointed at a copy an earlier publish replaced. */
    public int $relinked = 0;

    /** @var list<array{type: string, name: string, ids: list<int>, reason: string}> */
    public array $left = [];

    public function add(self $other): void
    {
        $this->identified += $other->identified;
        $this->takenOffLive += $other->takenOffLive;
        $this->relinked += $other->relinked;
        $this->left = [...$this->left, ...$other->left];
    }
}
