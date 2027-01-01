<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions;

use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\PublishingStudio\Actions\RollbackPublishingReleaseAction;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Support\RecordKeys;
use Capell\PublishingStudio\Support\RecordSites;
use Capell\PublishingStudio\Support\WorkspaceAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\Auth;
use Override;
use Throwable;

/**
 * Emergency one-click rollback to the version immediately preceding this
 * workspace's published version. Gated by PublishingStudioPermission.
 * (release manager role). Requires a textual reason and explicit
 * confirmation.
 */
class RollbackAction extends Action
{
    /** @var array<int, RecordSites> by the release to go back to, for this request */
    private array $changedSites = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::workspace.actions.rollback'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->requiresConfirmation()
            ->tooltip(__('capell-admin::workspace.actions.rollback_tooltip'))
            ->modalHeading(__('capell-admin::workspace.rollback.modal_heading'))
            ->modalDescription(fn (Workspace $record): string => $this->siteRefusal($record) ?? $this->description($record))
            ->modalSubmitAction(fn (Action $action, Workspace $record): Action|false => $this->siteRefusal($record) === null ? $action : false)
            ->authorize(fn (Workspace $record): bool => $this->userCanRollback($record))
            ->visible(fn (Workspace $record): bool => $this->rollbackTarget($record) instanceof Version)
            ->fillForm(static fn (): array => ['live_release' => Version::currentLive()?->id])
            ->schema(fn (Workspace $record): array => $this->siteRefusal($record) !== null ? [] : [
                Textarea::make('reason')
                    ->label(__('capell-admin::workspace.rollback.reason'))
                    ->rows(3)
                    ->required(),
                Hidden::make('live_release'),
            ])
            ->action(function (Workspace $record, array $data): void {
                $user = Auth::user();

                if (! $user instanceof AuthenticatedUser) {
                    return;
                }

                $target = $this->rollbackTarget($record);

                if (! $target instanceof Version) {
                    Notification::make()
                        ->title(__('capell-admin::workspace.notifications.rollback_failed'))
                        ->body(__('capell-publishing-studio::workspace.revisions.rollback_release_unavailable'))
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    (new Rollback)->rollbackTo($target, $user, (string) ($data['reason'] ?? ''), RecordKeys::int($data['live_release'] ?? null));
                } catch (Throwable $throwable) {
                    Notification::make()
                        ->title(__('capell-admin::workspace.notifications.rollback_failed'))
                        ->body(FailureReason::of($throwable)->toHtml())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('capell-admin::workspace.notifications.rolled_back'))
                    ->success()
                    ->send();
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'rollback';
    }

    private function userCanRollback(Workspace $workspace): bool
    {
        unset($workspace);

        $user = Auth::user();
        if (! $user instanceof AuthenticatedUser) {
            return false;
        }

        return CapellAbility::allowsFor($user, PublishingStudioPermission::RollbackWorkspace->value);
    }

    /** Why the window has no form: rolling back would change sites where this person may not do so. */
    private function siteRefusal(Workspace $workspace): ?string
    {
        $user = Auth::user();
        $target = $this->rollbackTarget($workspace);

        return ! $user instanceof AuthenticatedUser || ! $target instanceof Version
            || WorkspaceAccess::actorMayRollBackOn($user, fn (): RecordSites => $this->sitesChangedBy($target))
            ? null
            : (string) __('capell-publishing-studio::workspace.revisions.rollback_release_sites_forbidden');
    }

    private function description(Workspace $workspace): string
    {
        $target = $this->rollbackTarget($workspace);
        $sites = $target instanceof Version ? RollbackPublishingReleaseAction::siteNotice($this->sitesChangedBy($target)) : null;
        $savedSince = $target instanceof Version ? RollbackPublishingReleaseAction::savedSinceNotice($target) : null;

        return trim(__('capell-admin::workspace.rollback.modal_description') . ' ' . implode(' ', array_filter([$savedSince, $sites])));
    }

    private function sitesChangedBy(Version $target): RecordSites
    {
        return $this->changedSites[$target->id] ??= (new Rollback)->sitesChangedBy($target);
    }

    private function rollbackTarget(Workspace $workspace): ?Version
    {
        $published = Version::query()
            ->where('source_workspace_id', $workspace->id)
            ->latest('published_at')
            ->first();

        if (! $published instanceof Version) {
            return null;
        }

        return Version::query()
            ->where('id', '<', $published->id)
            ->whereNotNull('published_at')
            ->latest('published_at')
            ->first();
    }
}
