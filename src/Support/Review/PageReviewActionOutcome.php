<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support\Review;

use Capell\Core\EventSourcing\Exceptions\InvalidAggregateTransition;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishAbility;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

/**
 * Runs one Core review step and tells the user what happened. Core re-checks
 * the permission and the state, so a stale button can never change a page.
 */
final class PageReviewActionOutcome
{
    public static function canReview(Page $page): bool
    {
        $actor = Auth::user();

        return $actor !== null && PublishAbility::allows($actor, $page);
    }

    public static function attempt(Closure $step, string $successMessage): void
    {
        try {
            $step();
        } catch (AuthorizationException) {
            Notification::make()
                ->title(__('capell-publishing-studio::review.notifications.not_allowed'))
                ->danger()
                ->send();

            return;
        } catch (InvalidAggregateTransition) {
            Notification::make()
                ->title(__('capell-publishing-studio::review.notifications.not_in_review'))
                ->warning()
                ->send();

            return;
        }

        Notification::make()->title($successMessage)->success()->send();
    }
}
