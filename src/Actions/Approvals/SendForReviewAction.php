<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Approvals;

use Capell\Admin\Actions\Publishing\FindPagePublishersAction;
use Capell\Admin\Support\Notifications\NotificationBell;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\PublishingStudio\Support\ApprovalHistory;
use Capell\PublishingStudio\Support\PersonName;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Asks everybody who may publish this page, except whoever sends it, to look at what was saved. Sending it again while
 * it waits changes nothing and tells nobody twice.
 *
 * @method static void run(Model $record, Authenticatable $sender)
 */
final class SendForReviewAction
{
    use AsFake;
    use AsObject;

    /** @throws AuthorizationException */
    public function handle(Model $record, Authenticatable $sender): void
    {
        Gate::forUser($sender)->authorize('update', $record);

        throw_unless(
            ReviewableRecords::includes($record) && ! PageReviewGuard::isStagedCopy($record) && resolve(PageApprovals::class)->areOnFor($record),
            AuthorizationException::class,
        );

        // The new code runs before its migration does. What was typed is saved in the draft by now.
        if (! ApprovalRequest::isReady()) {
            Notification::make('sent-for-review')
                ->warning()
                ->title(__('capell-publishing-studio::approvals.not_ready'))
                ->body(__('capell-publishing-studio::approvals.not_ready_body'))
                ->send();

            return;
        }

        $isNew = DB::transaction(function () use ($record, $sender): bool {
            $isNew = $this->store($record, $sender);

            if ($isNew) {
                ApprovalHistory::sent($record, $sender);
            }

            return $isNew;
        }, attempts: 3);
        $told = $isNew ? $this->tellPublishers($record, $sender) : 0;
        $hasPublisher = ! $isNew || $told > 0 || FindPagePublishersAction::run($record)->isNotEmpty();

        Notification::make('sent-for-review')
            ->success()
            ->title(__('capell-publishing-studio::approvals.' . ($isNew ? 'sent' : 'sent_already')))
            ->body(match (true) {
                ! $isNew => null,
                ! $hasPublisher => (string) __('capell-publishing-studio::approvals.nobody_may_publish'),
                default => trans_choice('capell-publishing-studio::approvals.told', $told, ['count' => $told]),
            })
            ->send();
    }

    private function store(Model $record, Authenticatable $sender): bool
    {
        $key = ['record_type' => $record->getMorphClass(), 'record_id' => $record->getKey()];
        // What visitors see is changed in a draft; a page they do not see is changed itself.
        $draftId = PageReviewGuard::requiresReview($sender, $record) ? PageDraft::of($record)?->id : null;
        $values = [
            'site_id' => $record->getAttribute('site_id'),
            'page_draft_id' => $draftId,
            'requested_by' => $sender->getAuthIdentifier(),
            'requested_at' => now(),
            'sent_back_by' => null,
            'sent_back_at' => null,
            'note' => null,
        ];

        // Asking for a lock on a request that is not there yet makes MySQL hold the place of every new one, and two people
        // sending at the same moment would wait for each other. So a request is only locked once it exists.
        if (ApprovalRequest::query()->where($key)->doesntExist()
            && ApprovalRequest::query()->insertOrIgnore([...$key, ...$values, 'created_at' => now(), 'updated_at' => now()]) > 0) {
            return true;
        }

        $request = ApprovalRequest::query()->where($key)->lockForUpdate()->firstOrFail();

        if (! $request->wasSentBack() && $request->page_draft_id === $draftId && $request->isOpenFor($record)) {
            return false;
        }

        $request->fill($values)->save();

        return true;
    }

    /** @param  Model&Pageable<covariant Model>  $record */
    private function tellPublishers(Model&Pageable $record, Authenticatable $sender): int
    {
        // The request is stored by now and waits on their dashboard, so failing to tell people never makes sending fail.
        // In a transaction of its own: PostgreSQL refuses every later query in an open one once one has failed.
        try {
            return DB::transaction(static function () use ($record, $sender): int {
                $people = FindPagePublishersAction::run($record)->filter(static fn (User $person): bool => ! $person->is($sender instanceof User ? $sender : null)
                    && method_exists($person, 'notify') && NotificationBell::worksFor($person));

                if ($people->isEmpty()) {
                    return 0;
                }

                // A notice is drawn as HTML, so typed words are escaped to look as they were typed.
                Notification::make()
                    ->icon('heroicon-o-clipboard-document-check')
                    ->title(__('capell-publishing-studio::approvals.waiting_title', ['page' => e($record->name)]))
                    ->body(__('capell-publishing-studio::approvals.waiting_body', ['name' => e(PersonName::of($sender)), 'site' => e($record->site->name)]))
                    ->actions([Action::make('open')->label(__('capell-publishing-studio::approvals.open'))->url(GetEditPageResourceUrlAction::run($record))->markAsRead()])
                    ->sendToDatabase($people);

                return $people->count();
            });
        } catch (Throwable $throwable) {
            report($throwable);

            return 0;
        }
    }
}
