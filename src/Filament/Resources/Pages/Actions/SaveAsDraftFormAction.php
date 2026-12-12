<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Resources\Pages\Actions;

use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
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
            ->hidden(fn (): bool => $this->isEditingDraft())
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
        $active = WorkspaceContext::current();

        $radio = Radio::make('location')
            ->hiddenLabel()
            ->required()
            ->options($this->locationOptions($active))
            ->live();

        $select = Select::make('workspace_id')
            ->label(__('capell-admin::generic.workspace'))
            ->required()
            ->options($this->workspaceOptions($active))
            ->visible(fn (Get $get): bool => $get('location') === 'other');

        return [$radio, $select];
    }

    /** @return array<string, string> */
    private function locationOptions(?Workspace $active): array
    {
        $options = ['new' => __('capell-admin::message.save_as_draft_option_new')];

        if ($active instanceof Workspace) {
            $options['active'] = __('capell-admin::message.save_as_draft_option_active', ['workspace' => $active->name]);
        }

        if ($this->workspaceOptions($active) !== []) {
            $options['other'] = __('capell-admin::message.save_as_draft_option_other');
        }

        return $options;
    }

    /** @return array<int|string, string> */
    private function workspaceOptions(?Workspace $active): array
    {
        $query = Workspace::query()
            ->where('status', WorkspaceStatusEnum::Open);

        if ($active instanceof Workspace) {
            $query->where('id', '!=', $active->id);
        }

        return $query->get()
            ->filter(fn (Workspace $workspace): bool => auth()->user()?->can('update', $workspace) === true)
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        return [
            'location' => WorkspaceContext::isInWorkspace() ? 'active' : 'new',
        ];
    }

    private function isEditingDraft(): bool
    {
        $livewire = $this->getLivewire();
        $record = is_object($livewire) && method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;

        if (! $record instanceof Model) {
            return false;
        }

        return (int) $record->getAttribute('workspace_id') > 0;
    }
}
