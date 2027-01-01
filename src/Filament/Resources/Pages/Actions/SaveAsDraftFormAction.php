<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\Pages\Actions;

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\CreatePageDraftWorkspaceAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Http\Livewire\WorkspacePageDraftHandler;
use Capell\PublishingStudio\Models\Workspace;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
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
            ->modalDescription(__('capell-admin::message.save_as_draft_description'))
            ->modalSubmitActionLabel(__('capell-admin::button.save_as_draft_modal_submit'))
            // While its window is open it stays, so that somebody who lost the right meanwhile is told, not ignored.
            ->visible(fn (): bool => $this->editedPage() instanceof Page && ($this->isWindowOpen() || $this->locationOptions() !== []))
            ->beforeFormFilled(fn () => $this->refuseWithoutRight())
            ->beforeFormValidated(function (): void {
                $this->refuseWhenHeldMeanwhile();
                $this->refuseWithoutRight();
            })
            ->schema(fn (): array => $this->formSchema())
            ->fillForm(fn (): array => $this->defaults())
            ->action(function (array $data): void {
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
        // A page can be changed in one workspace at a time, so one that waits already is saved to that one alone.
        $options = $this->holderId() === null && $this->mayStartWorkspace() ? ['new' => __('capell-admin::message.save_as_draft_option_new')] : [];

        if ($this->workspaceOptions() !== []) {
            $options['other'] = __('capell-admin::message.save_as_draft_option_other');
        }

        return $options;
    }

    /** @return array<int|string, string> */
    private function workspaceOptions(): array
    {
        $holderId = $this->holderId();

        return Workspace::query()
            ->where('status', WorkspaceStatusEnum::Open)
            ->when($holderId !== null, static fn (Builder $query): Builder => $query->whereKey($holderId))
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

    /** The workspace that the page waits in already, if any. */
    private function holderId(): ?int
    {
        $page = $this->editedPage();

        return $page instanceof Page ? resolve(WorkspacePageDraftHandler::class)->workspaceHolding($page) : null;
    }

    /** Somebody else can have put the page in a workspace while the window was open. Then that workspace is named. */
    private function refuseWhenHeldMeanwhile(): void
    {
        $page = $this->editedPage();
        $chosen = $this->getRawData();
        $target = ($chosen['location'] ?? null) === 'other' ? Workspace::query()->find($chosen['workspace_id'] ?? null) : new Workspace;

        if ($page instanceof Page && $target instanceof Workspace) {
            resolve(WorkspacePageDraftHandler::class)->refuseWhenHeldElsewhere($page, $target);
        }
    }

    /** The live page in the editor. Articles and events have the same editor, but cannot wait in a workspace, so they get no entry. */
    private function editedPage(): ?Page
    {
        $livewire = $this->getLivewire();
        $record = is_object($livewire) && method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;

        return $record instanceof Page && (int) $record->getAttribute('workspace_id') === 0 ? $record : null;
    }
}
