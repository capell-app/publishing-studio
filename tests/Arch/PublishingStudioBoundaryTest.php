<?php

declare(strict_types=1);

use Capell\Core\Contracts\Extensions\ContributesWorkflowAttention;
use Capell\PublishingStudio\Actions\Workflow\BuildPublishingWorkflowAttentionItemsAction;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Models\WorkspaceApproval;
use Capell\PublishingStudio\Models\WorkspaceFieldComment;
use Capell\PublishingStudio\Models\WorkspaceReviewAssignment;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;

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

    expect($workflowContribution)->toBeArray()
        ->and($workflowContribution['class'] ?? null)->toBe(BuildPublishingWorkflowAttentionItemsAction::class)
        ->and((new ReflectionClass(BuildPublishingWorkflowAttentionItemsAction::class))->implementsInterface(ContributesWorkflowAttention::class))->toBeTrue()
        ->and($requirements)->toContain('capell-app/admin', 'capell-app/core');
});

it('uses extension seams without declaring ownership of foundation publication state', function (): void {
    $provider = file_get_contents(dirname(__DIR__, 2) . '/src/Providers/PublishingStudioServiceProvider.php');
    $source = file_get_contents(dirname(__DIR__, 2) . '/src/Actions/Workflow/BuildPublishingWorkflowAttentionItemsAction.php');

    expect($provider)->toContain(
        'PageEditExtender::TAG',
        'PageTableExtender::TAG',
        'ReleaseWorkspaceItemRegistry::class',
    )->and($source)->toContain(
        'ContributesWorkflowAttention',
        'WorkflowAttentionItemData',
    )->and($provider)->not->toContain(
        'class PublicationTransitionRequestData',
        'class PublishVisibilityStateEnum',
    );
});
