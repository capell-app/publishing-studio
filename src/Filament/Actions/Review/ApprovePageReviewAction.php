<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Actions\Review;

use Capell\Core\Actions\Publishing\Review\ApprovePageReviewAction as CoreApprovePageReviewAction;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\Review\ResolvePageReviewStatusAction;
use Capell\PublishingStudio\Support\Review\PageReviewActionOutcome;
use Filament\Actions\Action;
use Override;

/**
 * Signs off a page in review through Core's approve action. Shown only to
 * someone who may publish the page.
 */
class ApprovePageReviewAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-publishing-studio::review.actions.approve'))
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (mixed $record): bool => $record instanceof Page
                && PageReviewActionOutcome::canReview($record)
                && ResolvePageReviewStatusAction::run($record) === PageWorkflowStatus::InReview)
            ->requiresConfirmation()
            ->modalDescription(__('capell-publishing-studio::review.actions.approve_description'))
            ->action(function (mixed $record): void {
                if (! $record instanceof Page) {
                    return;
                }

                PageReviewActionOutcome::attempt(
                    fn () => CoreApprovePageReviewAction::run($record),
                    __('capell-publishing-studio::review.notifications.approved'),
                );
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'approvePageReview';
    }
}
