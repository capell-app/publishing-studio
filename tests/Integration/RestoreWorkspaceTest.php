<?php

declare(strict_types=1);

use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(CreatesAdminUser::class, TestingFrontend::class);

it('shows a page once in the preview of a workspace that was restored', function (): void {
    // Catches: deleting a workspace lets go of its live pages, and a restored one shows the live page beside its draft.
    test()->actingAsAdmin();
    $page = Page::factory()->createOne(['name' => 'Opening hours']);
    $workspace = Workspace::factory()->createOne();
    $draft = (new CopyOnWriteAction)->cloneForEdit($page->fresh()->fill(['name' => 'New opening hours']), $workspace);
    $workspace->delete();

    Livewire::test(ManagePublishingStudio::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make(RestoreAction::class)->table($workspace));

    $shown = WorkspaceContext::runWith($workspace->fresh(), fn (): array => Page::query()->where('uuid', $page->refresh()->uuid)->pluck('id')->all());

    expect($workspace->fresh()?->trashed())->toBeFalse()
        ->and($shown)->toBe([$draft->getKey()]);
});

it('leaves a page with the workspace that took it after the first one was deleted', function (): void {
    $page = Page::factory()->createOne();
    [$first, $second] = Workspace::factory()->count(2)->create()->all();
    (new CopyOnWriteAction)->cloneForEdit($page->fresh(), $first);
    $first->delete();
    (new CopyOnWriteAction)->cloneForEdit($page->fresh(), $second);

    $first->restore();

    expect($page->fresh()?->getAttribute('shadowed_by_workspace_id'))->toBe($second->getKey());
});

/** @return array{Page, Page, Workspace} the live page, its draft with another title or address, and the workspace after it came back */
function draftThatCameBack(string $address = '/tide-times'): array
{
    $domain = SiteDomain::factory()->default()->create();
    $page = Page::factory()->site($domain->site)->withTranslations($domain->site->language, ['title' => 'Live title', 'meta' => ['slug' => 'tide-times']])
        ->create(['visible_from' => now()->subYear(), 'visible_until' => null]);
    SetupPageUrlsAction::run($page);
    $workspace = Workspace::factory()->approved()->create(['base_version_id' => Version::liveId()]);
    $draft = (new CopyOnWriteAction)->cloneForEdit($page->refresh(), $workspace);
    throw_unless($draft instanceof Page, RuntimeException::class);
    AnchorStagedPageContentAction::run($page, $draft, $workspace);
    DB::table((new Translation)->getTable())->where('workspace_id', $workspace->id)->update(['title' => 'Draft title']);
    DB::table((new PageUrl)->getTable())->where('workspace_id', $workspace->id)->update(['url' => $address]);
    $workspace->delete();
    $workspace->restore();

    return [$page, $draft, $workspace->refresh()];
}

it('shows the draft at the address of the page in the preview of a restored workspace', function (): void {
    // Catches: the live address leads to the live page, which the preview hides, so the visitor got "not found".
    [$page, , $workspace] = draftThatCameBack();
    $address = PageUrl::query()->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->id)->sole()->full_url;
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => now(),
        'expires_at' => now()->addHour(),
    ]);
    $query = ['expires' => now()->addHour()->getTimestamp(), ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid, ResolveWorkspaceContext::TOKEN_PARAM => $link->token];
    ksort($query);
    $url = $address . '?' . http_build_query($query);

    $this->get($url . '&signature=' . hash_hmac('sha256', $url, config()->string('app.key')))->assertOk()->assertSee('Draft title');
});

it('keeps only the new address when a restored draft that changed it is saved again and published', function (): void {
    [$page, $draft, $workspace] = draftThatCameBack('/tides');

    AnchorStagedPageContentAction::run($page, $draft, $workspace);
    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

    expect(PageUrl::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereNull('deleted_at')
        ->where('pageable_type', $draft->getMorphClass())->where('pageable_id', $draft->id)->pluck('url')->all())->toBe(['/tides']);
});
