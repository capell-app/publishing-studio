<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions;

use Capell\PublishingStudio\Actions\DescribeWorkspaceSignOffsAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\InvalidWorkspaceApprovalException;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\WorkspaceApprovers;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Override;

class ApproveAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::workspace.actions.approve'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->tooltip(__('capell-admin::workspace.actions.approve_tooltip'))
            ->modalDescription(static fn (Workspace $record): string => self::beforeApproving($record))
            ->authorize('signOff')
            // Asked here and not only in the policy, because an administrator passes every policy.
            ->visible(static fn (Workspace $record): bool => Auth::user() instanceof AuthenticatedUser && WorkspaceApprovers::roundAllows(Auth::user(), $record))
            ->schema([
                Textarea::make('notes')
                    ->label(__('capell-admin::workspace.fields.approval_notes'))
                    ->rows(3)
                    ->nullable(),
            ])
            ->action(function (Workspace $record, array $data): void {
                $user = Auth::user();

                if (! $user instanceof AuthenticatedUser) {
                    return;
                }

                try {
                    $record->approve($user, notes: $data['notes'] ?? null);
                } catch (InvalidWorkspaceApprovalException) {
                    Notification::make()
                        ->title(__('capell-publishing-studio::workspace.approval.refused_title'))
                        ->body(__('capell-publishing-studio::workspace.approval.refused_body'))
                        ->danger()
                        ->send();

                    return;
                }

                $approved = $record->status === WorkspaceStatusEnum::Approved;

                Notification::make()
                    ->title($approved ? __('capell-admin::workspace.notifications.approved') : __('capell-publishing-studio::workspace.approval.given', [
                        'given' => $record->currentRoundApprovals()->count(),
                        'needed' => $record->requiredApprovalLevels(),
                    ]))
                    ->body(match (true) {
                        ! $approved => e(DescribeWorkspaceSignOffsAction::run($record, $user)),
                        Gate::allows('publish', $record) => (string) __('capell-publishing-studio::workspace.approval.publish_next'),
                        default => (string) __('capell-publishing-studio::workspace.approval.publish_by_others'),
                    })
                    ->status($approved ? 'success' : 'info')
                    ->send();
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'approve';
    }

    private static function beforeApproving(Workspace $workspace): string
    {
        $user = Auth::user();
        $given = $workspace->currentRoundApprovals()->count() + 1;
        $needed = $workspace->requiredApprovalLevels();

        return implode(' ', array_filter([
            $given < $needed
                ? (string) __('capell-publishing-studio::workspace.approval.one_of_several', ['given' => $given, 'needed' => $needed])
                : (string) __('capell-admin::workspace.actions.approve_description'),
            $user instanceof AuthenticatedUser && WorkspaceApprovers::isAuthor($user, $workspace) && WorkspaceApprovers::isAmong($user, WorkspaceApprovers::next($workspace))
                ? (string) __('capell-publishing-studio::workspace.approval.author_may')
                : null,
        ]));
    }
}
