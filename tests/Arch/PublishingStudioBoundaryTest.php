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
    $manifest = json_decode(
        file_get_contents(dirname(__DIR__, 2) . '/capell.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $workflowContribution = collect($manifest['contributes'] ?? [])->firstWhere('type', 'workflow-attention');

    expect($workflowContribution)->toBeArray()
        ->and($workflowContribution['class'] ?? null)->toBe(BuildPublishingWorkflowAttentionItemsAction::class)
        ->and(is_subclass_of(BuildPublishingWorkflowAttentionItemsAction::class, ContributesWorkflowAttention::class))->toBeTrue()
        ->and($manifest['dependencies']['requires'] ?? [])->toContain('capell-app/admin', 'capell-app/core');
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
