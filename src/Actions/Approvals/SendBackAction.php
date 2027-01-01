<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Approvals;

use Capell\Admin\Support\Notifications\NotificationBell;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\PublishingStudio\Support\ApprovalHistory;
use Capell\PublishingStudio\Support\PersonName;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Gives a page back to whoever sent it, with a note they see on the page. Anybody who may publish the page does this,
 * except for a change of their own. The draft stays as it is.
 *
 * @method static bool run(Model $record, Authenticatable $actor, string $note)
 */
final class SendBackAction
{
    use AsFake;
    use AsObject;

    /**
     * @return bool false when it does not wait any more
     *
     * @throws AuthorizationException
     */
    public function handle(Model $record, Authenticatable $actor, string $note): bool
    {
        throw_unless(PageReviewGuard::mayPublish($actor, $record), AuthorizationException::class);

        $request = DB::transaction(static function () use ($record, $actor, $note): ?ApprovalRequest {
            $request = ApprovalRequest::query()
                ->where('record_type', $record->getMorphClass())
                ->where('record_id', $record->getKey())
                ->lockForUpdate()
                ->first();

            if (! $request instanceof ApprovalRequest || $request->wasSentBack() || ! $request->isOpenFor($record)) {
                return null;
            }

            throw_if($request->isFrom($actor), AuthorizationException::class);

            $request->fill(['sent_back_by' => $actor->getAuthIdentifier(), 'sent_back_at' => now(), 'note' => $note])->save();
            ApprovalHistory::sentBack($record, $actor, $note);

            return $request;
        });

        if (! $request instanceof ApprovalRequest) {
            return false;
        }

        $this->tellSender($request, $record, $actor);

        return true;
    }

    private function tellSender(ApprovalRequest $request, Model $record, Authenticatable $actor): void
    {
        $sender = $request->requestedBy;

        if (! $record instanceof Pageable || $sender === null || ! NotificationBell::worksFor($sender)) {
            return;
        }

        // The note is on the page already, so failing to tell them changes nothing.
        // A notice is drawn as HTML, so typed words are escaped to look as they were typed.
        try {
            DB::transaction(static fn (): Notification => Notification::make()
                ->icon('heroicon-o-arrow-uturn-left')
                ->title(__('capell-publishing-studio::approvals.back_title', ['page' => e($record->name)]))
                ->body(__('capell-publishing-studio::approvals.back_body', ['name' => e(PersonName::of($actor)), 'note' => e($request->note)]))
                ->actions([Action::make('open')->label(__('capell-publishing-studio::approvals.open'))->url(GetEditPageResourceUrlAction::run($record))->markAsRead()])
                ->sendToDatabase($sender));
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
