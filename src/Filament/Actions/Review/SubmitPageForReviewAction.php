<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Actions\Review;

use Capell\Core\Actions\Publishing\Review\SubmitPageForReviewAction as CoreSubmitPageForReviewAction;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\PublishingStudio\Actions\Review\ResolvePageReviewStatusAction;
use Capell\PublishingStudio\Support\Review\PageReviewActionOutcome;
use Filament\Actions\Action;
use Illuminate\Support\Facades\Gate;
use Override;

/**
 * Sends a page to review through Core's submit action. Shown only to someone who
 * can edit the page, and only while the page can move into review.
 */
class SubmitPageForReviewAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-publishing-studio::review.actions.submit'))
            ->icon('heroicon-o-paper-airplane')
            ->color('gray')
            ->visible(fn (mixed $record): bool => $record instanceof Page
                && PageReviewGuard::isStagedCopy($record)
                && Gate::allows('update', $record)
                && ResolvePageReviewStatusAction::run($record)->canTransitionTo(PageWorkflowStatus::InReview))
            ->requiresConfirmation()
            ->modalDescription(__('capell-publishing-studio::review.actions.submit_description'))
            ->action(function (mixed $record): void {
                if (! $record instanceof Page) {
                    return;
                }

                PageReviewActionOutcome::attempt(
                    fn () => CoreSubmitPageForReviewAction::run($record),
                    __('capell-publishing-studio::review.notifications.submitted'),
                );
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'submitPageForReview';
    }
}
