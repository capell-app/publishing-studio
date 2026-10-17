<?php

declare(strict_types=1);

use Capell\PublishingStudio\Contracts\WorkspaceTableActionContributor;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Tables\PublishingStudioTable;
use Filament\Actions\Action;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

it('inserts tagged contributor actions after preview and before validate', function (): void {
    $contributorAbstract = WorkspaceTableActionContributor::class . '.test';

    app()->bind($contributorAbstract, fn (): WorkspaceTableActionContributor => new class implements WorkspaceTableActionContributor
    {
        #[Override]
        public function actions(): array
        {
            return [
                Action::make('peekless-preview'),
            ];
        }
    });

    app()->tag([$contributorAbstract], WorkspaceTableActionContributor::TAG);

    $table = PublishingStudioTable::configure(Table::make(Mockery::mock(HasTable::class)));

    $actionNames = collect($table->getRecordActions())
        ->filter(fn (mixed $action): bool => $action instanceof Action)
        ->map(function (mixed $action): string {
            if (! $action instanceof Action) {
                throw new RuntimeException('Expected a workspace action.');
            }

            $name = $action->getName();
            if (! is_string($name)) {
                throw new RuntimeException('Expected a named workspace action.');
            }

            return $name;
        })
        ->values();

    $previewIndex = $actionNames->search('preview');
    $peeklessPreviewIndex = $actionNames->search('peekless-preview');
    $validateIndex = $actionNames->search('validate');

    expect($previewIndex)->toBeInt()
        ->and($peeklessPreviewIndex)->toBeInt()
        ->and($validateIndex)->toBeInt();

    throw_if(! is_int($previewIndex) || ! is_int($peeklessPreviewIndex) || ! is_int($validateIndex), RuntimeException::class, 'Expected preview, peekless preview, and validate actions to be present.');

    expect($actionNames->all())
        ->toContain('preview')
        ->toContain('peekless-preview')
        ->toContain('validate')
        ->and($peeklessPreviewIndex)->toBeGreaterThan($previewIndex)
        ->and($peeklessPreviewIndex)->toBeLessThan($validateIndex);
});
