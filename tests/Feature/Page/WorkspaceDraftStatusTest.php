<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Http\Livewire\WorkspacePageDraftHandler;
use Capell\PublishingStudio\Models\Workspace;

it('recognises only drafts belonging to nonterminal workspaces', function (WorkspaceStatusEnum $status): void {
    $page = Page::factory()->create();
    $workspace = Workspace::factory()->create();
    (new CopyOnWriteAction)->cloneForEdit($page, $workspace);
    $workspace->update(['status' => $status]);

    expect(resolve(WorkspacePageDraftHandler::class)->hasActiveDraft($page))->toBe(! $status->isTerminal());
})->with(WorkspaceStatusEnum::cases());

it('ignores deleted workspaces and drafts of other pages', function (): void {
    $page = Page::factory()->create();
    $other = Page::factory()->create();
    $workspace = Workspace::factory()->create();
    (new CopyOnWriteAction)->cloneForEdit($other, $workspace);
    $handler = resolve(WorkspacePageDraftHandler::class);

    expect($handler->hasActiveDraft($page))->toBeFalse();

    (new CopyOnWriteAction)->cloneForEdit($page, $workspace);
    $workspace->delete();

    expect($handler->hasActiveDraft($page))->toBeFalse();
});

it('stops reporting an active draft once the last draft workspace is abandoned', function (): void {
    $page = Page::factory()->create();
    $workspace = Workspace::factory()->create();
    (new CopyOnWriteAction)->cloneForEdit($page, $workspace);
    $handler = resolve(WorkspacePageDraftHandler::class);

    expect($handler->hasActiveDraft($page))->toBeTrue();

    $workspace->markAbandoned();

    expect($handler->hasActiveDraft($page))->toBeFalse()
        ->and($handler->countDrafts($page))->toBe(1);
});

it('keeps reporting an active draft while one remains alongside an abandoned draft', function (): void {
    $page = Page::factory()->create();
    $abandoned = Workspace::factory()->create();
    $active = Workspace::factory()->create();
    $copyOnWrite = new CopyOnWriteAction;
    $copyOnWrite->cloneForEdit($page, $abandoned);

    $abandoned->markAbandoned();
    $copyOnWrite->clearShadow($page, $abandoned);
    $copyOnWrite->cloneForEdit($page, $active);
    $handler = resolve(WorkspacePageDraftHandler::class);

    expect($handler->hasActiveDraft($page))->toBeTrue();

    $active->markAbandoned();

    expect($handler->hasActiveDraft($page))->toBeFalse();
});
