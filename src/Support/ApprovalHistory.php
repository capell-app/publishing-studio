<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Admin\Support\Publishing\SavingMoment;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Core\Support\PageDrafts\PageDraftParts;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Capell\PublishingStudio\Actions\Approvals\TellSenderPublishedAction;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View as Views;
use Illuminate\Support\HtmlString;
use Illuminate\View\View;

/**
 * Who sent a page or article for review, who sent it back and who approved it. The request itself goes once it is
 * decided. The History of the page form lists them for everybody who may change it, while approvals are on.
 *
 * They are entries of the activity, not versions: an open form and a waiting draft take a new version for a change that
 * somebody else made to the page.
 */
final class ApprovalHistory
{
    private const string LOG = 'publishing-approvals';

    private const string SENT = 'sent';

    private const string BACK = 'back';

    private const string APPROVED = 'approved';

    private const string DRAWER = 'capell-admin::filament.actions.version-history';

    public static function register(): void
    {
        Views::composer(self::DRAWER, self::addToDrawer(...));

        Event::listen('eloquent.deleting: ' . PageDraft::class, static function (PageDraft $draft): void {
            self::draftPublished($draft);
        });
        Event::listen('eloquent.updated: ' . PageDraft::class, static function (PageDraft $draft): void {
            self::draftScheduled($draft);
        });
    }

    public static function sent(Model $record, Authenticatable $sender): void
    {
        self::keep(self::SENT, $record, $sender);
    }

    public static function sentBack(Model $record, Authenticatable $actor, string $note): void
    {
        self::keep(self::BACK, $record, $actor, $note);
    }

    /** Publishing it, or giving it a date, is the approval. What already went back was not approved by that. */
    public static function approved(Model $record, ApprovalRequest $request, ?Authenticatable $approver): void
    {
        if ($approver instanceof Authenticatable && ! $request->wasSentBack() && ! $request->isFrom($approver)) {
            self::keep(self::APPROVED, $record, $approver);
        }
    }

    /**
     * Only for somebody who may change the record. While approvals are off for its site nothing is said of them. The
     * entries stay, and are back when it is turned on again.
     *
     * @return list<array{text: string, note: string|null}> newest first
     */
    public static function of(Model $record): array
    {
        $siteId = $record->getAttributes()['site_id'] ?? null;

        // The switch alone decides here, not who reads: an Author may send for review while it is off too.
        if (! is_numeric($siteId) || ! PublishingStudioSettings::approvalsOn((int) $siteId)
            || ! ReviewableRecords::includes($record) || Gate::denies('update', $record)) {
            return [];
        }

        $zone = ScheduleTime::zoneFor($record);

        return array_values(ActivityLogCompat::activityModelClass()::query()
            ->with('causer')
            ->where('log_name', self::LOG)
            ->where('subject_type', $record->getMorphClass())
            ->whereIn('subject_id', self::copiesOf($record))
            ->latest('id')
            ->get()
            ->map(static function (Model $entry) use ($zone): array {
                $kept = ActivityLogCompat::properties($entry);
                $person = $entry->getAttribute('causer');
                $at = $entry->getAttribute('created_at');
                $what = in_array($kept['approval'] ?? null, [self::SENT, self::BACK], true) ? $kept['approval'] : self::APPROVED;

                return [
                    'text' => (string) __('capell-publishing-studio::approvals.history_' . $what, [
                        'name' => $person instanceof Authenticatable ? PersonName::of($person) : __('capell-publishing-studio::approvals.somebody'),
                        'time' => $at instanceof CarbonInterface ? SavingMoment::say($at, $zone) : '',
                    ]),
                    'note' => is_string($kept['note'] ?? null) ? $kept['note'] : null,
                ];
            })
            ->all());
    }

    /**
     * A copy from a workspace that took the place of the page has a number of its own. The approvals are still about the page.
     *
     * @return list<int>
     */
    private static function copiesOf(Model $record): array
    {
        $id = RecordKeys::of($record);
        $uuid = RecordUuidResolver::resolve($record);

        return $uuid === null ? [$id] : new RecordIdentity()->versionsOf($record, $uuid, $id);
    }

    /** Core's drawer has the versions and, for administrators, the activity. What was approved stands above them. */
    private static function addToDrawer(View $view): void
    {
        $record = $view->getData()['record'] ?? null;
        $approvals = $record instanceof Model ? self::of($record) : [];

        if ($approvals !== []) {
            $view->with(['approvals' => $approvals, 'versions' => new HtmlString(Views::file($view->getPath(), $view->getData())->render())])
                ->setPath(Views::getFinder()->find('capell-publishing-studio::history-with-approvals'));
        }
    }

    /** The draft of a live page is about to go because it was published. A discarded one goes without a word. */
    private static function draftPublished(PageDraft $draft): void
    {
        if (resolve(PageDraftParts::class)->publishing()?->is($draft) === true) {
            self::draftApproved($draft);
            self::draftIsLive($draft);
        }
    }

    private static function draftIsLive(PageDraft $draft): void
    {
        [$record, $request] = self::requestFor($draft);

        if ($record instanceof Model && $request instanceof ApprovalRequest && ApprovalRequest::isPublished($record)) {
            TellSenderPublishedAction::run($record, $request);
        }
    }

    /** @return array{Model|null, ApprovalRequest|null} */
    private static function requestFor(PageDraft $draft): array
    {
        $request = ApprovalRequest::isReady() ? ApprovalRequest::query()->where('page_draft_id', $draft->getKey())->first() : null;
        $class = Relation::getMorphedModel($draft->record_type) ?? $draft->record_type;

        if (! $request instanceof ApprovalRequest || ! is_a($class, Model::class, true)) {
            return [null, null];
        }

        return [$class::query()->withoutGlobalScopes()->find($draft->record_id), $request];
    }

    /** The draft of a live page got the date it goes live. A later date for it is no second approval. */
    private static function draftScheduled(PageDraft $draft): void
    {
        if (! $draft->wasChanged('goes_live_at')) {
            return;
        }

        if ($draft->getOriginal('goes_live_at') === null) {
            self::draftApproved($draft);
        } elseif ($draft->goes_live_at === null && $draft->wasChanged('revision') && ApprovalRequest::isReady()) {
            // Somebody who may not publish changed what was approved, which took its date away. It is sent for review again.
            ApprovalRequest::query()->where('page_draft_id', $draft->getKey())->delete();
        }
    }

    private static function draftApproved(PageDraft $draft): void
    {
        // One with a date was approved when it got that.
        if ($draft->getOriginal('goes_live_at') !== null) {
            return;
        }

        [$record, $request] = self::requestFor($draft);

        // A draft can also be written to a page that was taken off the site, which puts nothing live.
        if ($record instanceof Model && $request instanceof ApprovalRequest && ApprovalRequest::isPublished($record)) {
            self::approved($record, $request, Auth::user());
        }
    }

    private static function keep(string $what, Model $record, Authenticatable $person, ?string $note = null): void
    {
        activity(self::LOG)
            ->performedOn($record)
            ->causedBy($person instanceof Model ? $person : null)
            ->withProperties(array_filter(['approval' => $what, 'note' => $note], is_string(...)))
            ->log((string) __('capell-publishing-studio::approvals.activity_' . $what));
    }
}
