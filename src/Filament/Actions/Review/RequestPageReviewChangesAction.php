<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Actions\Review;

use Capell\Core\Actions\Publishing\Review\RequestPageReviewChangesAction as CoreRequestPageReviewChangesAction;
use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\Review\ResolvePageReviewStatusAction;
use Capell\PublishingStudio\Support\Review\PageReviewActionOutcome;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Override;

/**
 * Returns a page in review to its author with a note, through Core's
 * request-changes action. Shown only to someone who may publish the page.
 */
class RequestPageReviewChangesAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-publishing-studio::review.actions.request_changes'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->visible(fn (mixed $record): bool => $record instanceof Page
                && PageReviewActionOutcome::canReview($record)
                && ResolvePageReviewStatusAction::run($record) === PageWorkflowStatus::InReview)
            ->schema([
                Textarea::make('note')
                    ->label(__('capell-publishing-studio::review.actions.request_changes_note'))
                    ->helperText(__('capell-publishing-studio::review.actions.request_changes_note_help'))
                    ->required()
                    ->maxLength(1000),
            ])
            ->action(function (mixed $record, array $data): void {
                if (! $record instanceof Page) {
                    return;
                }

                PageReviewActionOutcome::attempt(
                    fn () => CoreRequestPageReviewChangesAction::run($record, (string) $data['note']),
                    __('capell-publishing-studio::review.notifications.changes_requested'),
                );
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'requestPageReviewChanges';
    }
}
