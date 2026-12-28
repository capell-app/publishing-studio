<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions\Review;

use Capell\Admin\Actions\Dashboard\ConstrainDashboardPageLanguageAction;
use Capell\Admin\Data\Dashboard\DashboardApprovalItemData;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PublishAbility;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\PublishingStudio\Support\PersonName;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Pages and articles that wait for this person: sent for review by somebody else, on the sites where they may publish.
 * Changes that wait in a workspace are on that workspace's list instead.
 *
 * @method static list<DashboardApprovalItemData> run(Authenticatable $actor, ?int $siteId = null, ?string $language = null)
 */
final class ListRecordsSentForReviewAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly DashboardSiteEvaluator $sites) {}

    /** @return list<DashboardApprovalItemData> */
    public function handle(Authenticatable $actor, ?int $siteId = null, ?string $language = null): array
    {
        if (! ApprovalRequest::isReady()) {
            return [];
        }

        $items = [];

        foreach ($this->sites->siteIds($actor, $siteId) as $candidate) {
            $items = [...$items, ...$this->sites->run($actor, $candidate, fn (): array => $this->onSite($actor, $candidate, $language))];
        }

        usort($items, static fn (DashboardApprovalItemData $left, DashboardApprovalItemData $right): int => [$left->submittedAt ?? '', $left->pageId] <=> [$right->submittedAt ?? '', $right->pageId]);

        return $items;
    }

    /** @return list<DashboardApprovalItemData> */
    private function onSite(Authenticatable $actor, int $siteId, ?string $language): array
    {
        $access = SiteAccess::forActor($actor);
        $items = [];

        foreach (ReviewableRecords::models() as $model) {
            $requests = ApprovalRequest::query()
                ->with(['draft', 'requestedBy'])
                ->where('site_id', $siteId)
                ->where('record_type', (new $model)->getMorphClass())
                ->whereNull('sent_back_at')
                ->get()
                ->reject(static fn (ApprovalRequest $request): bool => $request->isFrom($actor))
                ->keyBy('record_id');

            if ($requests->isEmpty()) {
                continue;
            }

            $records = $access->query($model)
                ->whereKey($requests->keys()->all())
                ->where('site_id', $siteId)
                ->when($language !== null, static fn (Builder $query): Builder => resolve(ConstrainDashboardPageLanguageAction::class)->handle($query, $access, (string) $language))
                ->with(['site', 'blueprint'])
                ->get();

            foreach ($records as $record) {
                $id = is_numeric($record->getKey()) ? (int) $record->getKey() : 0;
                $request = $requests->get($id);
                $address = GetEditPageResourceUrlAction::run($record);

                if ($address === null || ! $request instanceof ApprovalRequest || ! $request->isOpenFor($record)
                    || $record->getAttribute('blueprint') === null || ! PublishAbility::allows($actor, $record)) {
                    continue;
                }

                $items[] = new DashboardApprovalItemData(
                    pageId: $id,
                    siteId: $siteId,
                    siteName: $record->site->name,
                    title: $record->name,
                    submitter: $request->requestedBy instanceof Authenticatable ? PersonName::of($request->requestedBy) : (string) __('capell-publishing-studio::approvals.somebody'),
                    submittedAt: $request->requested_at->toIso8601String(),
                    deadline: null,
                    reviewUrl: $address,
                    recordType: $model,
                );
            }
        }

        return $items;
    }
}
