<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Widgets;

use Capell\Admin\Data\MessageData;
use Capell\Admin\Enums\AlertTypeEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Filament\Widgets\ResourceAlertsFilamentWidget;
use Capell\Core\Actions\GetResourceFromBlueprintAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PublishStatusEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\TableName;
use Capell\HtmlCache\Jobs\ClearAuthorisedPageCacheJob;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\HtmlCacheAuthorization;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Size;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Locked;

class PageAlertsFilamentWidget extends ResourceAlertsFilamentWidget
{
    public ?Pageable $record = null;

    #[Locked]
    public ?int $recordKey = null;

    private ?Page $resolvedRecord = null;

    public function mount(): void
    {
        $this->recordKey ??= $this->initialRecordKey();
    }

    public function hydrate(): void
    {
        $this->recordKey ??= $this->initialRecordKey();
    }

    public function clearCacheAction(): Action
    {
        return Action::make('clearCache')
            ->label(__('capell-publishing-studio::workspace.refresh_page_for_visitors'))
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->link()
            ->size(Size::Small)
            ->visible(fn (): bool => $this->canClearPageCache())
            ->authorize(fn (): bool => $this->canClearPageCache())
            ->action(function (): void {
                $record = $this->pageRecord();
                $actor = auth()->user();

                if (! $record instanceof Page || ! $actor instanceof Model || ! $actor instanceof Authenticatable || ! $this->canClearPageCache()) {
                    return;
                }

                dispatch(new ClearAuthorisedPageCacheJob($actor, $record));

                Notification::make()
                    ->title(__('capell-publishing-studio::workspace.cache_clear_queued'))
                    ->info()
                    ->send();
            });
    }

    public function viewSiteAction(): Action
    {
        return Action::make('viewSite')
            ->label(__('capell-admin::button.edit_site'))
            ->link()
            ->url(function (): ?string {
                $site = $this->pageRecord()?->site;

                return $site instanceof Site
                    ? SiteResource::getUrl('edit', ['record' => $site->id])
                    : null;
            });
    }

    public function viewCanonicalsAction(): Action
    {
        return Action::make('viewCanonicals')
            ->label(__('capell-admin::button.view_pages'))
            ->visible(function (): bool {
                $record = $this->pageRecord();

                return $record instanceof Page && (bool) $record->canonical_pages_count;
            })
            ->url(
                function (): string {
                    $record = $this->pageRecord();

                    return self::getResource()::getUrl(
                        'index',
                        $record instanceof Page ? ['filters[filter][canonical_page_id]' => $record->getKey()] : [],
                    );
                },
            );
    }

    protected static function getCachedPage(Pageable $page): ?CachedModelUrl
    {
        if (! self::hasHtmlCacheIntegration()) {
            return null;
        }

        return CachedModelUrl::query()
            ->where('cacheable_type', $page->getMorphClass())
            ->where('cacheable_id', $page->getKey())
            ->oldest('cached_at')
            ->first();
    }

    /**
     * @return Collection<string, MessageData>
     */
    protected function buildAlerts(): Collection
    {
        $record = $this->pageRecord();
        $alerts = collect();

        if (! $record instanceof Page) {
            return $alerts;
        }

        $pageStatus = $this->draftStatusAlert();

        if ($pageStatus instanceof MessageData) {
            $alerts->put('pageStatus', $pageStatus);
        }

        if ($record->trashed()) {
            $alerts->put('deleted', new MessageData(
                message: __('capell-admin::message.resource_deleted'),
                type: AlertTypeEnum::Warning,
                icon: 'heroicon-m-exclamation-triangle',
            ));
        }

        $site = $record->site;

        if ($site instanceof Site && $site->trashed()) {
            $alerts->put('deleted_site', new MessageData(
                message: __('capell-admin::message.page_site_deleted'),
                type: AlertTypeEnum::Warning,
                icon: 'heroicon-m-exclamation-triangle',
                action: $this->viewSiteAction(),
            ));
        }

        // The addresses of a copy are in its workspace; from outside it seems to have none.
        PageReviewGuard::runInRecordContext($record, static fn (): Page => $record->loadCount('pageUrls'));

        if ($record->page_urls_count === 0) {
            $alerts->put('missingUrl', new MessageData(
                message: __('capell-admin::message.page_no_urls'),
                type: AlertTypeEnum::Warning,
                icon: 'heroicon-o-link',
            ));
        }

        $record->loadCount('canonicalPages');

        if (($record->canonical_pages_count ?? 0) > 0) {
            $alerts->put('referenced', new MessageData(
                message: __('capell-admin::message.canonical_page_count', [
                    'count' => $record->canonical_pages_count,
                ]),
                type: AlertTypeEnum::Info,
                icon: 'heroicon-o-information-circle',
                action: $this->viewCanonicalsAction(),
            ));
        }

        switch ($record->publish_status) {
            case PublishStatusEnum::pending:
                $alerts->put('pending', new MessageData(
                    message: __('capell-admin::message.resource_pending', [
                        'date' => $record->visible_from?->diffForHumans(),
                        'name' => __('capell-admin::generic.page'),
                    ]),
                    type: AlertTypeEnum::Warning,
                    icon: 'heroicon-o-clock',
                ));
                break;
            case PublishStatusEnum::expired:
                $alerts->put('expired', new MessageData(
                    message: __('capell-admin::message.resource_expired', [
                        'date' => $record->visible_until?->diffForHumans(),
                        'name' => app()->getLocale() === 'de' ? __('capell-admin::generic.page') : strtolower(__('capell-admin::generic.page')),
                    ]),
                    type: AlertTypeEnum::Warning,
                    icon: 'heroicon-o-clock',
                ));
                break;
        }

        $cachedPage = static::getCachedPage($record);
        if ($cachedPage instanceof CachedModelUrl && $this->showsSomethingOlder($cachedPage, $record) && $this->canClearPageCache()) {
            $alerts->put('cached', new MessageData(
                message: __('capell-publishing-studio::approvals.visitors_see_older'),
                type: AlertTypeEnum::Info,
                icon: 'heroicon-o-check-badge',
                action: $this->clearCacheAction(),
            ));
        }

        return $alerts;
    }

    protected function pageRecord(): ?Page
    {
        if ($this->resolvedRecord instanceof Page) {
            return $this->resolvedRecord;
        }

        if ($this->record instanceof Page) {
            $this->recordKey ??= (int) $this->record->getKey();
            $this->resolvedRecord = $this->hydratePageRecord($this->record);

            return $this->resolvedRecord;
        }

        if ($this->recordKey === null) {
            return null;
        }

        $this->resolvedRecord = PageReviewGuard::runForRecordKey(Page::class, $this->recordKey, fn (): ?Page => Page::query()
            ->withTrashed()
            ->find($this->recordKey));

        if (! $this->resolvedRecord instanceof Page) {
            return null;
        }

        $this->resolvedRecord = $this->hydratePageRecord($this->resolvedRecord);

        return $this->resolvedRecord;
    }

    private static function hasHtmlCacheIntegration(): bool
    {
        return CapellCore::isPackageInstalled('capell-app/html-cache')
            && Schema::hasTable(TableName::resolve('cached_model_urls'))
            && class_exists(CachedModelUrl::class)
            && class_exists(ClearAuthorisedPageCacheJob::class)
            && class_exists(HtmlCacheAuthorization::class);
    }

    /** Whether the stored copy was made before the page or its words last changed. A draft beside the page changes neither. */
    private function showsSomethingOlder(CachedModelUrl $stored, Page $page): bool
    {
        $words = PageReviewGuard::runInRecordContext($page, static fn (): mixed => $page->translations()->max('updated_at'));
        $changed = max($page->updated_at?->toDateTimeString() ?? '', is_string($words) ? $words : '');

        return $stored->cached_at !== null && $stored->cached_at->toDateTimeString() < $changed;
    }

    /**
     * Refreshing a page for visitors is an HTML cache clear, so it needs the
     * cache clear permission on every site the page has an address on.
     */
    private function canClearPageCache(): bool
    {
        $record = $this->pageRecord();

        return self::hasHtmlCacheIntegration()
            && $record instanceof Page
            && HtmlCacheAuthorization::canClearPage(auth()->user(), $record);
    }

    private function hydratePageRecord(Page $page): Page
    {
        return PageReviewGuard::runInRecordContext($page, static fn (): Page => $page->load([
            'site' => fn (BuilderContract $query): BuilderContract => $query->withTrashed(),
            'type',
            'pageUrls',
        ]));
    }

    private function draftStatusAlert(): ?MessageData
    {
        $record = $this->pageRecord();

        if (! $record instanceof Page) {
            return null;
        }

        $workspaceId = $record->getAttribute('workspace_id');

        if ($workspaceId === null || (int) $workspaceId === 0) {
            return null;
        }

        $workspace = $record->workspace;

        $actions = [];

        $previewUrl = rescue(fn (): ?string => $record->pageUrls->first()?->full_url, null, false);

        if ($previewUrl !== null && $previewUrl !== '') {
            $actions[] = Action::make('previewDraft')
                ->label(__('capell-admin::button.preview'))
                ->link()
                ->size(Size::Small)
                ->icon('heroicon-o-eye')
                ->url($previewUrl)
                ->openUrlInNewTab();
        }

        $actions[] = Action::make('openWorkspace')
            ->label(__('capell-admin::message.page_status_open_workspace'))
            ->link()
            ->size(Size::Small)
            ->url(WorkspaceResource::getUrl('index'));

        return new MessageData(
            message: __('capell-admin::message.page_status_draft', [
                'workspace' => $workspace->name ?? '—',
            ]),
            type: AlertTypeEnum::Info,
            icon: 'heroicon-o-document-text',
            action: $actions,
        );
    }

    /**
     * @return class-string<PageResource>
     */
    private function getResource(): string
    {
        $record = $this->pageRecord();
        $resource = GetResourceFromBlueprintAction::run(
            $record instanceof Blueprintable ? $record->getBlueprint() : null,
        );

        return is_a($resource, PageResource::class, true) ? $resource : PageResource::class;
    }

    private function initialRecordKey(): ?int
    {
        if ($this->record instanceof Pageable) {
            return (int) $this->record->getKey();
        }

        $routeRecord = request()->route('record');

        if ($routeRecord instanceof Pageable) {
            return (int) $routeRecord->getKey();
        }

        if (is_numeric($routeRecord)) {
            return (int) $routeRecord;
        }

        return null;
    }
}
