<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions;

use Capell\PublishingStudio\Actions\DescribeWorkspaceSignOffsAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceApprovers;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Override;

/** In review, for whoever cannot approve it now: what it still needs, and from whom. */
class SignOffsAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-publishing-studio::workspace.approval.sign_offs'))
            ->icon(Heroicon::OutlinedClock)
            ->color('gray')
            ->authorize('view')
            ->visible(static fn (Workspace $record): bool => $record->status === WorkspaceStatusEnum::InReview && ! WorkspaceApprovers::mayApprove(auth()->user(), $record))
            ->requiresConfirmation()
            ->modalHeading(static fn (Workspace $record): string => (string) __('capell-publishing-studio::workspace.approval.given', [
                'given' => $record->currentRoundApprovals()->count(),
                'needed' => $record->requiredApprovalLevels(),
            ]))
            ->modalDescription(static fn (Workspace $record): string => DescribeWorkspaceSignOffsAction::run($record, auth()->user()))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-publishing-studio::workspace.preview_links.close'));
    }

    public static function getDefaultName(): ?string
    {
        return 'signOffs';
    }
}
