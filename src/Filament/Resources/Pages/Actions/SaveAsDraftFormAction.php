<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\Pages\Actions;

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\CreatePageDraftWorkspaceAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Override;

class SaveAsDraftFormAction extends Action
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The editor's own Save draft saves the page in place; this action stages
        // the changes in a workspace instead, and says so on every page.
        $this->label(__('capell-publishing-studio::workspace.save_to_workspace'))
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->modalHeading(__('capell-admin::button.save_as_draft_modal_heading'))
            ->modalDescription(fn (): string => (string) ($this->isForPage() ? __('capell-admin::message.save_as_draft_description') : __('capell-publishing-studio::workspace.pages_only_here')))
            ->modalSubmitActionLabel(__('capell-admin::button.save_as_draft_modal_submit'))
            ->modalSubmitAction(fn (Action $action): Action|false => $this->isForPage() ? $action : false)
            ->modalCancelActionLabel(fn (): ?string => $this->isForPage() ? null : (string) __('capell-publishing-studio::workspace.revisions.close'))
            // While its window is open it stays, so that somebody who lost the right meanwhile is told, not ignored.
            ->visible(fn (): bool => $this->isEditingLiveRecord() && ($this->isWindowOpen() || $this->mayWorkInWorkspaces()))
            ->beforeFormFilled(fn () => $this->refuseWithoutRight())
            ->beforeFormValidated(fn () => $this->refuseWithoutRight())
            ->schema(fn (): array => $this->isForPage() ? $this->formSchema() : [])
            ->fillForm(fn (): array => $this->isForPage() ? $this->defaults() : [])
            ->action(function (array $data): void {
                if (! $this->isForPage()) {
                    return;
                }

                $livewire = $this->getLivewire();

                if (is_object($livewire) && method_exists($livewire, 'saveAsDraftWithLocation')) {
                    $livewire->saveAsDraftWithLocation($data);
                }
            });
    }

    public static function getDefaultName(): ?string
    {
        return 'saveAsDraft';
    }

    /** @return array<int, Component> */
    private function formSchema(): array
    {
        $radio = Radio::make('location')
            ->hiddenLabel()
            ->required()
            ->options($this->locationOptions())
            ->live();

        $select = Select::make('workspace_id')
            ->label(__('capell-admin::generic.workspace'))
            ->required()
            ->options($this->workspaceOptions())
            ->visible(fn (Get $get): bool => $get('location') === 'other');

        return [$radio, $select];
    }

    /** @return array<string, string> */
    private function locationOptions(): array
    {
        $options = $this->mayStartWorkspace() ? ['new' => __('capell-admin::message.save_as_draft_option_new')] : [];

        if ($this->workspaceOptions() !== []) {
            $options['other'] = __('capell-admin::message.save_as_draft_option_other');
        }

        return $options;
    }

    /** @return array<int|string, string> */
    private function workspaceOptions(): array
    {
        return Workspace::query()
            ->where('status', WorkspaceStatusEnum::Open)
            ->get()
            ->filter(fn (Workspace $workspace): bool => auth()->user()?->can('update', $workspace) === true)
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        return ['location' => array_key_first($this->locationOptions())];
    }

    /** Whether this person can save to a workspace at all: a new one, or one that is open now. */
    private function mayWorkInWorkspaces(): bool
    {
        return $this->mayStartWorkspace() || $this->workspaceOptions() !== [];
    }

    /** The page is saved into the new workspace as well, so both rights are asked, as the save itself does. */
    private function mayStartWorkspace(): bool
    {
        $user = auth()->user();

        return $user instanceof AuthenticatedUser
            && $user->can('create', Workspace::class)
            && $user->can('update', CreatePageDraftWorkspaceAction::make()->build(new Page, $user));
    }

    /** Closes the window and leaves the form as it is. */
    private function refuseWithoutRight(): void
    {
        if ($this->mayWorkInWorkspaces()) {
            return;
        }

        Notification::make('not-saved-to-workspace')
            ->title(__('capell-publishing-studio::workspace.not_saved_to_workspace'))
            ->body(__('capell-publishing-studio::workspace.not_saved_to_workspace_body'))
            ->warning()
            ->persistent()
            ->send();

        $this->cancel();
    }

    private function isWindowOpen(): bool
    {
        $mounted = data_get($this->getLivewire(), 'mountedActions');

        return is_array($mounted) && in_array($this->getName(), array_column($mounted, 'name'), true);
    }

    /** Articles and events have the same editor, but only a page can be put in a workspace from it. On the others the window says so. */
    private function isForPage(): bool
    {
        return $this->editedRecord() instanceof Page;
    }

    private function isEditingLiveRecord(): bool
    {
        $record = $this->editedRecord();

        return $record instanceof Model && (int) $record->getAttribute('workspace_id') === 0;
    }

    private function editedRecord(): ?Model
    {
        $livewire = $this->getLivewire();
        $record = is_object($livewire) && method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;

        return $record instanceof Model ? $record : null;
    }
}
