<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Approvals;

use Capell\Admin\Support\Notifications\NotificationBell;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Support\Users\AccountEmail;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Traits\Localizable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Tells whoever sent a page or article for review that visitors see it now, or from which date, in their own
 * language. Not when they published it themselves, or may not see it any more.
 *
 * @method static void run(Model $record, ApprovalRequest $request)
 */
final class TellSenderPublishedAction
{
    use AsFake;
    use AsObject;
    use Localizable;

    public function handle(Model $record, ApprovalRequest $request): void
    {
        $sender = $request->requestedBy;

        if (! $record instanceof Pageable || ! $record instanceof Publishable || ! $sender instanceof Authenticatable || $request->isFrom(Auth::user())) {
            return;
        }

        // After the publish is committed, so that a notice that fails never takes the publish with it.
        $siteId = $request->site_id;
        DB::afterCommit(function () use ($record, $sender, $siteId): void {
            try {
                if (! NotificationBell::worksFor($sender)
                    || ! PermissionTeamContext::run($siteId, static fn (): bool => Gate::forUser($sender)->allows('view', $record), $sender)) {
                    return;
                }

                $from = $record->getAttribute('visible_from');
                $goesLiveAt = $from instanceof CarbonInterface && $record->publishVisibilityState() === PublishVisibilityStateEnum::scheduled ? $from : null;

                // A notice is drawn as HTML, so typed words are escaped to look as they were typed.
                $this->withLocale(AccountEmail::locale($sender), static fn (): Notification => Notification::make()
                    ->icon($goesLiveAt === null ? 'heroicon-o-check-circle' : 'heroicon-o-clock')
                    ->title($goesLiveAt === null
                        ? __('capell-publishing-studio::approvals.published_title', ['page' => e($record->name)])
                        : __('capell-publishing-studio::approvals.planned_title', ['page' => e($record->name), 'date' => ScheduleTime::format($goesLiveAt, ScheduleTime::zoneFor($record), weekday: true)]))
                    ->actions([Action::make('open')->label(__('capell-publishing-studio::approvals.open'))->url(GetEditPageResourceUrlAction::run($record))->markAsRead()])
                    ->sendToDatabase($sender));
            } catch (Throwable $throwable) {
                report($throwable);
            }
        });
    }
}
