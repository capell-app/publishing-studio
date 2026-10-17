<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageEditExtender;
use Capell\PublishingStudio\Actions\Workflow\BuildPublishingWorkflowAttentionItemsAction;
use Capell\PublishingStudio\Actions\Workflow\BuildPublishingWorkflowCommandCenterAction;
use Capell\PublishingStudio\Filament\Pages\PublishingWorkflowPage;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Models\WorkspaceFieldComment;
use Capell\PublishingStudio\Models\WorkspaceReviewAssignment;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;
use Filament\Actions\Action;
use Illuminate\Contracts\Auth\Authenticatable;

it('owns the advanced editorial collaboration models', function (): void {
    expect(PublishingStudioServiceProvider::ADVANCED_EDITORIAL_MODELS)->toBe([
        Workspace::class,
        WorkspaceApproval::class,
        WorkspaceFieldComment::class,
        WorkspaceReviewAssignment::class,
    ]);
});

it('contributes workflow attention through the foundation manifest contract', function (): void {
    $manifestJson = file_get_contents(dirname(__DIR__, 2) . '/capell.json');

    if (! is_string($manifestJson)) {
        throw new RuntimeException('Unable to read the Publishing Studio manifest.');
    }

    $manifest = json_decode(
        $manifestJson,
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    if (! is_array($manifest)) {
        throw new RuntimeException('Expected the Publishing Studio manifest to decode to an object.');
    }

    $contributions = $manifest['contributes'] ?? null;
    $dependencies = $manifest['dependencies'] ?? null;

    if (! is_array($contributions) || ! is_array($dependencies)) {
        throw new RuntimeException('Expected the Publishing Studio manifest to declare contributions and dependencies.');
    }

    $workflowContribution = collect($contributions)->first(
        static fn (mixed $contribution): bool => is_array($contribution)
            && ($contribution['type'] ?? null) === 'workflow-attention',
    );

    if (! is_array($workflowContribution)) {
        throw new RuntimeException('Expected a workflow-attention manifest contribution.');
    }

    $requirements = $dependencies['requires'] ?? null;

    if (! is_array($requirements)) {
        throw new RuntimeException('Expected the Publishing Studio manifest to declare required packages.');
    }

    expect($workflowContribution['class'] ?? null)->toBe(BuildPublishingWorkflowAttentionItemsAction::class)
        ->and($requirements)->toContain('capell-app/admin', 'capell-app/core');
});

it('offers editorial form actions through the registered page edit seam', function (): void {
    $actions = collect(app()->tagged(PageEditExtender::TAG))
        ->flatMap(static fn (PageEditExtender $extender): array => $extender->getFormActions());

    expect($actions->map(static fn (Action $action): ?string => $action->getName())->all())
        ->toContain('saveAsDraft', 'publish', 'resubmitForReview');
    $saveDraft = $actions->first(static fn (Action $action): bool => $action->getName() === 'saveAsDraft');
    throw_unless($saveDraft instanceof Action, RuntimeException::class, 'Expected the save draft action.');
    expect($saveDraft->getLabel())->toBe(__('capell-admin::button.save_as_draft'));
});

it('exposes actionable publishing attention through the workflow contract', function (): void {
    $builder = new class
    {
        public function attentionCount(?Authenticatable $user = null): int
        {
            return 2;
        }
    };
    app()->instance(BuildPublishingWorkflowCommandCenterAction::class, $builder);
    $items = (new BuildPublishingWorkflowAttentionItemsAction)->attentionItems();

    expect($items)->toHaveCount(1)
        ->and($items[0]->count)->toBe(2)
        ->and($items[0]->severity)->toBe('warning')
        ->and($items[0]->label)->toBe(__('capell-publishing-studio::workflow.dashboard.label'))
        ->and($items[0]->url)->toBe(PublishingWorkflowPage::getUrl());
});
