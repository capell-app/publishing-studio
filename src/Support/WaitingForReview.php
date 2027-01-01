<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\PublishingStudio\Models\ApprovalRequest;
use Illuminate\Database\Eloquent\Model;

/**
 * Which pages and articles visitors have not seen wait for review. Read once for each kind and request, because lists
 * ask for every row.
 */
final class WaitingForReview
{
    /** @var array<string, array<int, true>> */
    private array $waiting = [];

    public function includes(Model $record): bool
    {
        $type = $record->getMorphClass();

        $this->waiting[$type] ??= ApprovalRequest::isReady()
            ? ApprovalRequest::query()
                ->where('record_type', $type)
                ->whereNull('page_draft_id')
                ->whereNull('sent_back_at')
                ->get(['record_id'])
                ->mapWithKeys(static fn (ApprovalRequest $request): array => [$request->record_id => true])
                ->all()
            : [];

        return isset($this->waiting[$type][RecordKeys::of($record)]);
    }
}
