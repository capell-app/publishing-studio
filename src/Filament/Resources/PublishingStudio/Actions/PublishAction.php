<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions;

use Capell\Admin\Support\Publishing\SetupAdviceWarning;
use Capell\PublishingStudio\Actions\ListPublishBlockersAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\EmbargoActiveException;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Exceptions\PublishBlockedByChecksException;
use Capell\PublishingStudio\Exceptions\ReleaseWindowClosedException;
use Capell\PublishingStudio\Exceptions\StaleWorkspaceException;
use Capell\PublishingStudio\Exceptions\UrlCollisionException;
use Capell\PublishingStudio\Filament\Concerns\AsksBeforeReplacingLiveChanges;
use Capell\PublishingStudio\Filament\Concerns\ListsPublishBlockers;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\ReleaseWindowGuard;
use Capell\PublishingStudio\Support\WorkspaceSetupAdvice;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\Auth;
use Override;

class PublishAction extends Action
{
    use AsksBeforeReplacingLiveChanges;
    use ListsPublishBlockers;

    /** @var array<int, array<int|string, mixed>> */
    private array $collisionCache = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::workspace.actions.publish'))
            ->icon(Heroicon::OutlinedRocketLaunch)
            ->color('primary')
            ->requiresConfirmation()
            ->tooltip(__('capell-admin::workspace.actions.publish_tooltip'))
            ->authorize('publish')
            ->visible(fn (Workspace $record): bool => $record->status === WorkspaceStatusEnum::Approved)
            ->modalDescription(fn (Workspace $record): string => SetupAdviceWarning::before(WorkspaceSetupAdvice::warning($record), $this->describeReport($record)))
            ->schema(function (Workspace $record): array {
                $guard = new ReleaseWindowGuard;
                $user = Auth::user();
                $canBypass = $user instanceof AuthenticatedUser
                    && $user->can(config('capell.publishing-studio.release_windows.bypass_permission', 'publish_outside_release_window'));

                $conflictFields = $this->liveChangeFields($record);

                if ($guard->isOpen() || ! $canBypass) {
                    return $conflictFields;
                }

                return [
                    ...$conflictFields,
                    Checkbox::make('bypass_window')
                        ->label(__('capell-admin::workspace.publish.bypass_window'))
                        ->helperText($this->windowHelperText($guard))
                        ->default(false),
                ];
            })
            ->action(function (Workspace $record, array $data): void {
                $user = Auth::user();

                if (! $user instanceof AuthenticatedUser) {
                    return;
                }

                $publisher = new Publisher;

                $collisions = $this->collisionsFor($record);
                $replaceLiveState = $this->agreedLiveState($data);
                // The window opened before live changed, so it never showed what the person would be agreeing to.
                $wasNotAsked = $this->liveChanges($record)->hasConflicts() && $replaceLiveState === null;

                if ($collisions !== [] || $wasNotAsked) {
                    Notification::make()
                        ->title(__('capell-admin::workspace.notifications.publish_blocked'))
                        ->body(trim($this->describeReport($record) . ' ' . ($wasNotAsked ? __('capell-publishing-studio::workspace.live_edit_conflict.reopen') : '')))
                        ->danger()
                        ->send();

                    return;
                }

                $bypassWindow = (bool) ($data['bypass_window'] ?? false)
                    && $user->can(config('capell.publishing-studio.release_windows.bypass_permission', 'publish_outside_release_window'));

                try {
                    $publisher->publish($record, $user, bypassWindow: $bypassWindow, replaceLiveState: $replaceLiveState);
                } catch (ReleaseWindowClosedException $exception) {
                    Notification::make()
                        ->title(__('capell-admin::workspace.notifications.publish_window_closed'))
                        ->body($exception->getMessage())
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                } catch (PublishBlockedByChecksException $exception) {
                    $this->notifyBlockers(
                        (string) __('capell-publishing-studio::scheduler.blockers.not_published'),
                        (string) __('capell-publishing-studio::scheduler.blockers.not_published_body'),
                        ListPublishBlockersAction::run($record, $exception->checkResults),
                    );

                    return;
                } catch (LiveEditConflictException $exception) {
                    $this->notifyLiveChangedAgain($exception);

                    return;
                } catch (EmbargoActiveException $exception) {
                    Notification::make()
                        ->title(__('capell-admin::workspace.notifications.publish_failed'))
                        ->body(__('capell-publishing-studio::workspace.publish_refused.embargo', ['time' => $exception->embargoUntil->isoFormat('LLL') . ' (' . $exception->embargoUntil->getTimezone()->getName() . ')']))
                        ->danger()
                        ->send();

                    return;
                } catch (UrlCollisionException|StaleWorkspaceException $exception) {
                    Notification::make()
                        ->title(__('capell-admin::workspace.notifications.publish_failed'))
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('capell-admin::workspace.notifications.published'))
                    ->success()
                    ->send();
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'publish';
    }

    private function windowHelperText(ReleaseWindowGuard $guard): string
    {
        $nextOpensAt = $guard->nextOpensAt();
        if (! $nextOpensAt instanceof CarbonImmutable) {
            return (string) __('capell-admin::workspace.publish.window_closed');
        }

        return (string) __('capell-admin::workspace.publish.window_next', [
            'at' => $nextOpensAt->toDateTimeString(),
        ]);
    }

    /** @return array<int|string, mixed> */
    private function collisionsFor(Workspace $workspace): array
    {
        return $this->collisionCache[$workspace->id] ??= (new Publisher)->detectUrlCollisions($workspace);
    }

    private function describeReport(Workspace $workspace): string
    {
        $collisions = $this->collisionsFor($workspace);
        $hasLiveChanges = $this->liveChanges($workspace)->hasConflicts();

        if ($collisions === [] && ! $hasLiveChanges) {
            return __('capell-admin::workspace.publish.ready');
        }

        $messages = [];

        if ($collisions !== []) {
            $messages[] = trans_choice('capell-admin::workspace.publish.url_collisions', count($collisions), ['count' => count($collisions)]);
        }

        if ($hasLiveChanges) {
            $messages[] = $this->describeLiveChanges($workspace);
        }

        return implode(' ', $messages);
    }
}
