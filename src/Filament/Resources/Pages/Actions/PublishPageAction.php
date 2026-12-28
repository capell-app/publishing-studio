<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\Pages\Actions;

use Capell\Admin\Support\Publishing\SetupAdviceWarning;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Filament\Concerns\AsksBeforeReplacingLiveChanges;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Support\WorkspaceSetupAdvice;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;
use Override;
use Throwable;

class PublishPageAction extends Action
{
    use AsksBeforeReplacingLiveChanges;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn (Pageable $record): string => $this->buttonLabel($record))
            ->icon('heroicon-o-rocket-launch')
            ->color('primary')
            ->authorize(fn (Pageable $record): bool => $this->userCanPublish($record))
            ->visible(fn (Pageable $record): bool => $this->shouldBeVisible($record))
            ->disabled(fn (Pageable $record): bool => $this->shouldBeDisabled($record))
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::message.publish_heading'))
            ->modalDescription(fn (Pageable $record): HtmlString => new HtmlString(SetupAdviceWarning::before($this->setupAdvice($record), $this->buildModalDescription($record))))
            ->schema(function (Pageable $record): array {
                $workspace = $this->workspace($record);

                return $workspace?->status === WorkspaceStatusEnum::Approved ? $this->liveChangeFields($workspace) : [];
            })
            ->action(function (Pageable $record, array $data): void {
                $workspace = $this->workspace($record);

                if (! $workspace instanceof Workspace) {
                    return;
                }

                try {
                    resolve(Publisher::class)->publish($workspace, auth()->user(), replaceLiveState: $this->agreedLiveState($data));
                } catch (LiveEditConflictException $exception) {
                    $this->notifyLiveChangedAgain($exception);

                    return;
                } catch (Throwable $throwable) {
                    Notification::make()
                        ->title(__('capell-admin::workspace.notifications.publish_failed'))
                        ->body($throwable->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('capell-admin::message.published_notification', ['page' => $record->name]))
                    ->success()
                    ->send();

                $livewire = $this->getLivewire();

                if (is_object($livewire) && method_exists($livewire, 'redirectToLive')) {
                    $livewire->redirectToLive();
                }
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'publish';
    }

    private function userCanPublish(Pageable $record): bool
    {
        $user = auth()->user();
        $workspace = $this->workspace($record);

        if ($user === null || ! $workspace instanceof Workspace) {
            return false;
        }

        return $user->can('publish', $workspace);
    }

    private function shouldBeVisible(Pageable $record): bool
    {
        if (method_exists($record, 'isLive') && $record->isLive()) {
            return false;
        }

        $status = $this->workspace($record)?->status;

        return in_array($status, [
            WorkspaceStatusEnum::Open,
            WorkspaceStatusEnum::InReview,
            WorkspaceStatusEnum::Approved,
        ], true);
    }

    private function shouldBeDisabled(Pageable $record): bool
    {
        return $this->workspace($record)?->status === WorkspaceStatusEnum::InReview;
    }

    private function buttonLabel(Pageable $record): string
    {
        $workspace = $this->workspace($record);

        if (! $workspace instanceof Workspace) {
            return __('capell-admin::button.publish');
        }

        $pageCount = Page::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->count();

        if ($pageCount > 1) {
            return __('capell-admin::button.publish_workspace_n_pages', ['count' => $pageCount]);
        }

        return __('capell-admin::button.publish');
    }

    /** Advice from the setup on any page that goes live with this one, ready for the description, which is HTML. */
    private function setupAdvice(Pageable $record): ?string
    {
        $workspace = $this->workspace($record);
        $warning = $workspace instanceof Workspace ? WorkspaceSetupAdvice::warning($workspace) : null;

        return $warning === null ? null : e($warning);
    }

    private function buildModalDescription(Pageable $record): string
    {
        $workspace = $this->workspace($record);

        if (! $workspace instanceof Workspace) {
            return '';
        }

        if ($workspace->status === WorkspaceStatusEnum::InReview) {
            return __('capell-admin::message.publish_waiting_for_approval');
        }

        $pageCount = Page::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->count();

        $description = $pageCount > 1
            ? __('capell-admin::message.publish_multi_page', ['count' => $pageCount])
            : __('capell-admin::message.publish_single_page', ['page' => $record->name]);

        if ($workspace->status === WorkspaceStatusEnum::Approved && $this->liveChanges($workspace)->hasConflicts()) {
            return $description . ' ' . e($this->describeLiveChanges($workspace));
        }

        return $description;
    }

    private function workspace(Pageable $record): ?Workspace
    {
        $workspaceId = $record->getAttributes()['workspace_id'] ?? null;

        if ($workspaceId === null) {
            return null;
        }

        if (! is_numeric($workspaceId)) {
            return null;
        }

        return Workspace::query()
            ->whereKey((int) $workspaceId)
            ->first();
    }
}
