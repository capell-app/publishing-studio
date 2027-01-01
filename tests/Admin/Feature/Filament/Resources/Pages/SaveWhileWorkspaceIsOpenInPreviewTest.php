<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Http\Livewire\WorkspacePageDraftHandler;
use Capell\PublishingStudio\Http\Middleware\ResolveWorkspaceContext;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    WorkspaceContext::clear();
    PublishingStudioSettings::fake(['workspaces_enabled' => true, 'approvals' => []], false);
    Route::get('/_open-a-preview', static fn (): Response => new Response('ok'))->name('open-a-preview');
    test()->actingAsAdmin();
    app()->instance('test.page', Page::factory()->withTranslations()->create(['name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null]));
    app()->instance('test.workspace', Workspace::factory()->create(['name' => 'Spring campaign', 'status' => WorkspaceStatusEnum::Open]));
});

afterEach(fn () => WorkspaceContext::clear());

function pageBeingSaved(): Page
{
    $page = resolve('test.page');
    assert($page instanceof Page);

    return $page;
}

function springCampaign(): Workspace
{
    $workspace = resolve('test.workspace');
    assert($workspace instanceof Workspace);

    return $workspace;
}

function personSaving(): User
{
    $person = auth()->user();
    assert($person instanceof User);

    return $person;
}

/** The cookie a browser gets when this person opens the preview link of a workspace. */
function previewCookieOf(Workspace $workspace, Authenticatable $person): string
{
    $link = PreviewLink::query()->create(['workspace_id' => $workspace->id, 'token' => PreviewLink::generateToken(), 'issued_at' => now(), 'expires_at' => now()->addHour()]);
    $request = Request::create(URL::temporarySignedRoute('open-a-preview', now()->addHour(), [
        ResolveWorkspaceContext::QUERY_PARAM => $workspace->uuid,
        ResolveWorkspaceContext::TOKEN_PARAM => $link->token,
    ]));
    $request->setUserResolver(static fn (): Authenticatable => $person);

    foreach (resolve(ResolveWorkspaceContext::class)->handle($request, static fn (): Response => new Response('ok'))->headers->getCookies() as $cookie) {
        if ($cookie->getName() === ResolveWorkspaceContext::COOKIE_NAME) {
            return (string) $cookie->getValue();
        }
    }

    throw new RuntimeException('Opening the preview gave no cookie.');
}

function pageFormWithPreviewOpen(): Testable
{
    return Livewire::withCookie(ResolveWorkspaceContext::COOKIE_NAME, previewCookieOf(springCampaign(), personSaving()))
        ->test(EditPage::class, ['record' => pageBeingSaved()->getRouteKey()]);
}

function copyInSpring(): ?Page
{
    return Page::query()->withoutGlobalScopes()->where('uuid', pageBeingSaved()->uuid)->where('workspace_id', springCampaign()->id)->first();
}

it('puts Save to the open workspace first behind the arrow, and saves there without touching the live page', function (): void {
    $form = pageFormWithPreviewOpen();
    $page = $form->instance();
    assert($page instanceof EditPage);
    $menu = collect($page->getCachedHeaderActions())
        ->filter(static fn (mixed $action): bool => $action instanceof ActionGroup)
        ->flatMap(static fn (ActionGroup $group): array => array_values(array_filter($group->getFlatActions(), static fn (Action $action): bool => $action->isVisible())));

    expect($menu->first()?->getLabel())->toBe('Save to Spring campaign');

    $form->set('data.name', 'Longer hours')->callAction('saveToOpenWorkspace')->assertHasNoFormErrors();

    expect(copyInSpring()?->name)->toBe('Longer hours')
        ->and(pageBeingSaved()->refresh()->name)->toBe('Opening hours');
});

it('asks once before Save goes live, and does what is answered', function (bool $toWorkspace): void {
    $form = pageFormWithPreviewOpen()->set('data.name', 'Longer hours')->mountAction('save')
        ->assertActionMounted('save')
        ->assertMountedActionModalSee('Save to Spring campaign instead?');

    expect(pageBeingSaved()->refresh()->name)->toBe('Opening hours')->and(copyInSpring())->toBeNull();

    $form->callMountedAction($toWorkspace ? ['toOpenWorkspace' => true] : [])->assertHasNoFormErrors()->assertActionNotMounted('save');

    expect(pageBeingSaved()->refresh()->name)->toBe($toWorkspace ? 'Opening hours' : 'Longer hours')
        ->and(copyInSpring()?->name)->toBe($toWorkspace ? 'Longer hours' : null);
})->with(['to the workspace' => true, 'live' => false]);

it('says no word of it while workspaces are off', function (): void {
    $cookie = previewCookieOf(springCampaign(), personSaving());
    PublishingStudioSettings::fake(['workspaces_enabled' => false, 'approvals' => []], false);

    Livewire::withCookie(ResolveWorkspaceContext::COOKIE_NAME, $cookie)
        ->test(EditPage::class, ['record' => pageBeingSaved()->getRouteKey()])
        ->assertActionHidden('saveToOpenWorkspace')
        ->assertDontSee('Spring campaign')
        ->set('data.name', 'Longer hours')
        ->callAction('save')
        ->assertActionNotMounted('save');

    expect(pageBeingSaved()->refresh()->name)->toBe('Longer hours');
});

it('offers no workspace that would refuse the page, or that this person has not open', function (string $case): void {
    $opener = personSaving();

    if ($case === 'the page waits in another workspace') {
        (new CopyOnWriteAction)->cloneForEdit(pageBeingSaved(), Workspace::factory()->create(['name' => 'Summer', 'status' => WorkspaceStatusEnum::Open]));
    } elseif ($case === 'somebody else opened the preview') {
        $opener = User::factory()->createOne();
        $opener->assignRole(personSaving()->roles);
    } elseif ($case === 'it is in review by now') {
        $cookie = previewCookieOf(springCampaign(), $opener);
        springCampaign()->update(['status' => WorkspaceStatusEnum::InReview]);
    }

    request()->setUserResolver(static fn (): ?Authenticatable => auth()->user());
    request()->cookies->set(ResolveWorkspaceContext::COOKIE_NAME, $cookie ?? previewCookieOf(springCampaign(), $opener));

    expect(resolve(WorkspacePageDraftHandler::class)->openWorkspaceFor(pageBeingSaved()))->toBe($case === 'nothing stands in the way' ? ['id' => springCampaign()->id, 'name' => 'Spring campaign'] : null);
})->with(['nothing stands in the way', 'the page waits in another workspace', 'somebody else opened the preview', 'it is in review by now']);
