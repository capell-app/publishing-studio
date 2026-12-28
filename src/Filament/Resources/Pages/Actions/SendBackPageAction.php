<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\Pages\Actions;

use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\PublishingStudio\Actions\Approvals\SendBackAction;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Override;

/**
 * Send back, for whoever may publish what somebody sent for review: in the line that says who asked, and the first line
 * behind the arrow of the page's Publish button.
 */
final class SendBackPageAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-publishing-studio::approvals.send_back'))
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('gray')
            ->visible(static fn (?Model $record): bool => self::isFor($record))
            ->modalDescription(__('capell-publishing-studio::approvals.send_back_body'))
            ->modalSubmitActionLabel(__('capell-publishing-studio::approvals.send_back'))
            ->schema([
                Textarea::make('note')
                    ->label(__('capell-publishing-studio::approvals.note'))
                    ->required()
                    ->maxLength(1000),
            ])
            ->action(static function (?Model $record, array $data, Component $livewire): void {
                $actor = Auth::user();

                if (! $record instanceof Model || ! $actor instanceof Authenticatable) {
                    return;
                }

                try {
                    $done = SendBackAction::run($record, $actor, is_string($data['note'] ?? null) ? $data['note'] : '');
                } catch (AuthorizationException) {
                    Notification::make('send-back-refused')->danger()->title(__('capell-publishing-studio::approvals.not_allowed'))->send();

                    return;
                }

                $done
                    ? Notification::make('sent-back')->success()->title(__('capell-publishing-studio::approvals.back_done'))->send()
                    : Notification::make('not-waiting')->warning()->title(__('capell-publishing-studio::approvals.not_waiting'))->send();

                // The other place that offers it, and the note, are drawn again.
                $livewire->dispatch('refresh-alerts');
            });
    }

    #[Override]
    public static function getDefaultName(): string
    {
        return 'sendBack';
    }

    /** Whether this waits for review and the person signed in may decide about it. */
    public static function isFor(?Model $record): bool
    {
        $actor = Auth::user();
        $request = $record instanceof Model ? ApprovalRequest::of($record) : null;

        return $record instanceof Model && $request instanceof ApprovalRequest && $actor instanceof Authenticatable
            && ! $request->wasSentBack() && ! $request->isFrom($actor) && $request->isOpenFor($record)
            && PageReviewGuard::mayPublish($actor, $record);
    }
}
