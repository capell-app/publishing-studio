<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Actions\Review;

use Capell\Core\Actions\Publishing\Review\ApprovePageReviewAction as CoreApprovePageReviewAction;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\PublishingStudio\Actions\Review\ResolvePageReviewStatusAction;
use Capell\PublishingStudio\Support\Review\PageReviewActionOutcome;
use Capell\PublishingStudio\Support\Review\StagedPageReview;
use Filament\Actions\Action;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * Signs off a page in review through Core's approve action. Shown only to
 * someone who may publish the page. When the changes were staged for review,
 * the review is approved on the staged copy, where the reviewer sees them, and
 * approving signs off those staged changes so they can be published.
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
                && ResolvePageReviewStatusAction::run($record) === PageWorkflowStatus::InReview
                && PageReviewGuard::isStagedCopy($record))
            ->requiresConfirmation()
            ->modalDescription(__('capell-publishing-studio::review.actions.approve_description'))
            ->action(function (mixed $record): void {
                if (! $record instanceof Page) {
                    return;
                }

                PageReviewActionOutcome::attempt(
                    fn () => DB::transaction(function () use ($record): void {
                        CoreApprovePageReviewAction::run($record);

                        $actor = Auth::user();

                        if ($actor instanceof AuthenticatedUser) {
                            StagedPageReview::approve($record, $actor);
                        }
                    }),
                    __('capell-publishing-studio::review.notifications.approved'),
                );
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'approvePageReview';
    }
}
