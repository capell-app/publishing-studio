<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Concerns;

use Capell\PublishingStudio\Actions\DescribeLiveEditConflictsAction;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Rebaser;
use Capell\PublishingStudio\RebaseReport;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;

/**
 * The choice every Publish button gives when the live site changed after the
 * draft was started: see what changed, then replace it or stop.
 */
trait AsksBeforeReplacingLiveChanges
{
    /** @var array<int, RebaseReport> */
    private array $liveChangeReports = [];

    private function liveChanges(Workspace $workspace): RebaseReport
    {
        return $this->liveChangeReports[$workspace->id] ??= (new Rebaser)->analyse($workspace);
    }

    /**
     * Asks before live changes are replaced, and carries the exact live state
     * the person was shown so a change made after that is not replaced unseen.
     *
     * @return list<Checkbox|Hidden>
     */
    private function liveChangeFields(Workspace $workspace): array
    {
        $report = $this->liveChanges($workspace);

        if (! $report->hasConflicts()) {
            return [];
        }

        return [
            Hidden::make('live_state')->default((new Rebaser)->liveState($report)),
            Checkbox::make('replace_live_changes')
                ->label(__('capell-publishing-studio::workspace.live_edit_conflict.replace'))
                ->helperText(__('capell-publishing-studio::workspace.live_edit_conflict.replace_help'))
                ->accepted()
                ->default(false),
        ];
    }

    private function describeLiveChanges(Workspace $workspace): string
    {
        $report = $this->liveChanges($workspace);

        return trans_choice('capell-publishing-studio::workspace.live_edit_conflict.warning', $report->conflictCount(), [
            'count' => $report->conflictCount(),
            'names' => implode(', ', DescribeLiveEditConflictsAction::run($report->conflicts(), $report->differences())),
        ]);
    }

    /**
     * The live state the person agreed to replace, if they did.
     *
     * @param  array<array-key, mixed>  $data
     */
    private function agreedLiveState(array $data): ?string
    {
        $liveState = $data['live_state'] ?? null;

        return ($data['replace_live_changes'] ?? false) === true && is_string($liveState) ? $liveState : null;
    }

    /** Live changed between opening the window and confirming it. */
    private function notifyLiveChangedAgain(LiveEditConflictException $exception): void
    {
        Notification::make()
            ->title(__('capell-admin::workspace.notifications.publish_blocked'))
            ->body(e((string) __('capell-publishing-studio::workspace.live_edit_conflict.changed_again', [
                'names' => implode(', ', DescribeLiveEditConflictsAction::run($exception->conflicts, $exception->differences)),
            ])))
            ->danger()
            ->persistent()
            ->send();
    }
}
