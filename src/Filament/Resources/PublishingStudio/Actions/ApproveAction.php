<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions;

use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\InvalidWorkspaceApprovalException;
use Capell\PublishingStudio\Models\Workspace;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\Auth;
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
            ->modalDescription(__('capell-admin::workspace.actions.approve_description'))
            ->authorize('approve')
            ->visible(fn (Workspace $record): bool => $record->status === WorkspaceStatusEnum::InReview)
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

                Notification::make()
                    ->title(__('capell-admin::workspace.notifications.approved'))
                    ->success()
                    ->send();
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'approve';
    }
}
