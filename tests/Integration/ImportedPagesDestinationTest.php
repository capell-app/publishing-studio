<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use Capell\MigrationAssistant\Actions\Imports\ExecuteExternalPageImportAction;
use Capell\MigrationAssistant\Contracts\PageImportTargetResolver;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Data\ExternalImportPreview;
use Capell\MigrationAssistant\Data\ExternalPageImportTargetData;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\CompareVersionPage;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\WorkspaceResource;
use Capell\PublishingStudio\Filament\Widgets\PagesInWorkspacesAlertWidget;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('migration-assistant.paths.exports', 'framework/testing/arrival-export-' . uniqid());
    WorkspaceContext::clear();
    test()->actingAsAdmin();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

afterEach(fn () => WorkspaceContext::clear());

/** A parent and a child page, exported and then deleted, as somebody does who moves them. */
function arrivalArchive(): string
{
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->withTranslations($language)->create();
    $parent = Page::factory()->site($site)->withTranslations($language)->create(['name' => 'Arrival parent', 'visible_from' => now()->subDay()]);
    $child = Page::factory()->site($site)->withTranslations($language)->create(['name' => 'Arrival child', 'parent_id' => $parent->id, 'visible_from' => now()->subDay()]);
    $archive = resolve(PageExportService::class)->exportPages([$parent->id, $child->id], new ExportOptions);
    $child->forceDelete();
    $parent->forceDelete();

    return $archive;
}

/** @return array{ImportSession, string} The import, and what the command said. */
function arrivalImport(): array
{
    $archive = arrivalArchive();
    $exit = Artisan::call('migration-assistant:import', ['archive' => $archive, '--sync' => true, '--workspace-name' => 'Arrivals', '--actor' => (string) auth()->id()]);
    $output = (string) preg_replace('/\s+/', ' ', Artisan::output());
    File::delete($archive);
    expect($exit)->toBe(0, $output);

    return [ImportSession::query()->latest('id')->firstOrFail(), $output];
}

/** @return list<int> */
function arrivalWorkspaceIds(): array
{
    return array_values(array_map(
        static fn (mixed $id): int => is_numeric($id) ? (int) $id : -1,
        Page::query()->withoutGlobalScopes()->whereIn('name', ['Arrival parent', 'Arrival child'])->pluck('workspace_id')->all(),
    ));
}

it('puts imported pages in Pages while workspaces are off, because nobody could open a workspace', function (): void {
    // Bug caught: the import made a workspace all the same. Its pages answered 404, were in no list and could not be opened.
    $this->setWorkspacesEnabled(false);

    [$session, $output] = arrivalImport();

    expect(arrivalWorkspaceIds())->toBe([0, 0])
        ->and(Workspace::query()->count())->toBe(0)
        ->and($session->targetContextId())->toBeNull()
        ->and($output)->toContain(__('migration-assistant::imports.destination.live', ['live' => 2]))
        ->and($output)->toContain(PageResource::getUrl('index'));

    $child = Page::query()->where('name', 'Arrival child')->sole();
    expect($child->parent_id)->toBe(Page::query()->where('name', 'Arrival parent')->sole()->id);
    $this->get(PageResource::getUrl('edit', ['record' => $child]))->assertOk();
});

it('refuses the import command in one sentence for somebody who may import and may not create a workspace', function (): void {
    // Bug caught: the refusal ended in a stack trace.
    $this->setWorkspacesEnabled(true);
    $archive = arrivalArchive();
    $person = User::factory()->create(['name' => 'Ada Page']);
    $role = Role::findOrCreate('site_importer', 'web');
    $role->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::PageImport->value, 'web'));
    DB::table('model_has_roles')->insert(['team_id' => Site::query()->sole()->id, 'role_id' => $role->id, 'model_type' => $person->getMorphClass(), 'model_id' => $person->id]);
    auth()->logout();

    $exit = Artisan::call('migration-assistant:import', ['archive' => $archive, '--sync' => true, '--actor' => (string) $person->id]);
    $said = trim((string) preg_replace('/\s+/', ' ', Artisan::output()));
    File::delete($archive);

    expect($exit)->toBe(1)
        ->and($said)->toContain(__('capell-publishing-studio::import.person_refused', ['person' => 'Ada Page']))
        ->and($said)->not->toContain('.php')
        ->and(Workspace::query()->count())->toBe(0)
        ->and(ImportSession::query()->count())->toBe(0)
        ->and(arrivalWorkspaceIds())->toBe([]);
});

it('says which workspace imported pages wait in and leads to it', function (): void {
    $this->setWorkspacesEnabled(true);

    [$session, $output] = arrivalImport();
    $workspace = Workspace::query()->sole();

    expect(arrivalWorkspaceIds())->toBe([$workspace->id, $workspace->id])
        ->and($output)->toContain(__('capell-publishing-studio::import.waiting', ['workspace' => 'Arrivals', 'pages' => 2, 'approvals' => $workspace->requiredApprovalLevels()]))
        ->and(data_get(DescribeImportDestinationAction::run($session), 'url'))->toBe(WorkspaceResource::getUrl('compare', ['record' => $workspace->id]));
});

it('lets the person who imported publish the pages from the screen the import leads to', function (): void {
    // Bug caught: that screen showed the pages and had no action on it.
    $this->setWorkspacesEnabled(true);
    arrivalImport();
    $workspace = Workspace::query()->sole();
    // Bug caught: an import asked for two people, so the only owner of a site could never publish it.
    expect($workspace->settings)->toBeNull();

    $screen = Livewire::test(CompareVersionPage::class, ['record' => $workspace->id])
        ->assertOk()
        ->assertSee('Arrival parent')
        ->assertActionHidden('publish')
        ->callAction('submitForApproval')
        ->assertHasNoActionErrors();
    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::InReview)
        // The next step is no longer to submit it.
        ->and(data_get(DescribeImportDestinationAction::run(ImportSession::query()->sole()), 'message'))
        ->toBe(__('capell-publishing-studio::import.under_way', ['workspace' => 'Arrivals', 'pages' => 2, 'status' => $workspace->status->getLabel()]));
    $screen->callAction('approve')->assertHasNoActionErrors();
    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Approved);
    $screen->callAction('publish')->assertHasNoActionErrors()->assertActionHidden('preview');

    expect($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published)
        ->and(Page::query()->whereIn('name', ['Arrival parent', 'Arrival child'])->count())->toBe(2)
        ->and(data_get(DescribeImportDestinationAction::run(ImportSession::query()->sole()), 'message'))
        ->toBe(__('capell-publishing-studio::import.published', ['workspace' => 'Arrivals']));
});

it('no longer sends anybody to publish pages that were deleted from the workspace, and makes no preview link by itself', function (): void {
    $this->setWorkspacesEnabled(true);
    [$session] = arrivalImport();
    Livewire::test(CompareVersionPage::class, ['record' => Workspace::query()->sole()->id])->assertOk();
    expect(PreviewLink::query()->count())->toBe(0);

    Page::query()->withoutGlobalScopes()->whereIn('name', ['Arrival parent', 'Arrival child'])->forceDelete();

    expect(data_get(DescribeImportDestinationAction::run($session), 'message'))->toBe(__('migration-assistant::imports.destination.gone'));
});

it('keeps a page from another system a draft when the person named may not publish, and publishes for one who may', function (bool $mayPublish): void {
    // Bug caught: with workspaces off these pages go to Pages, and a command signs nobody in, so nothing asked for the right to publish.
    $this->setWorkspacesEnabled(false);
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->withTranslations($language)->create();
    $layout = Layout::factory()->site($site)->create();
    $actor = $mayPublish ? test()->createUserWithRole('super_admin') : User::factory()->create();
    assert($actor instanceof User);

    if (! $mayPublish) {
        DB::table('model_has_roles')->insert(['team_id' => $site->id, 'role_id' => Role::findOrCreate('site_editor')->id, 'model_type' => $actor->getMorphClass(), 'model_id' => $actor->id]);
    }

    auth()->logout();

    $result = ExecuteExternalPageImportAction::run(
        new ExternalImportPreview(target: 'page', creates: 1, skips: 0, rows: [['row' => 1, 'action' => 'create', 'attributes' => ['name' => 'Old post', 'visible_from' => now()->subYear()->toDateTimeString()]]]),
        new ExternalPageImportTargetData(siteId: $site->id, layoutId: $layout->id, blueprintId: Blueprint::factory()->page()->create()->id, languageId: $language->id),
        actor: $actor,
    );
    $page = Page::query()->withoutGlobalScopes()->where('name', 'Old post')->sole();

    expect($result->report->errors)->toBe([])
        ->and(PublishSentinel::isDraftValue($page->visible_from))->toBe(! $mayPublish)
        ->and($result->report->notes)->toBe($mayPublish ? [] : [__('migration-assistant::imports.notes.review_draft', ['pages' => 'Old post'])]);
})->with(['may publish' => true, 'may not' => false]);

it('offers no workspace action on that screen to somebody who may only look', function (): void {
    $this->setWorkspacesEnabled(true);
    $reader = User::factory()->create();
    $workspace = Workspace::factory()->open()->create();
    $workspace->forceFill(['created_by' => $reader->id])->saveQuietly();
    $reader->givePermissionTo([
        Permission::findOrCreate('ViewAny:Workspace', 'web'),
        Permission::findOrCreate('View:Workspace', 'web'),
    ]);
    test()->actingAs($reader);

    Livewire::test(CompareVersionPage::class, ['record' => $workspace->id])
        ->assertOk()
        ->assertActionHidden('edit')
        ->assertActionHidden('submitForApproval')
        ->assertActionHidden('approve')
        ->assertActionHidden('publish');
});

it('names above the Pages list the new pages that wait in a workspace', function (): void {
    // Bug caught: the list showed nothing of them, and nothing said that they were somewhere else.
    $this->setWorkspacesEnabled(true);
    arrivalImport();
    $workspace = Workspace::query()->sole();
    $said = __('capell-publishing-studio::import.list_waiting', ['workspace' => 'Arrivals', 'pages' => 2]);

    expect(PageResource::getWidgets())->toContain(PagesInWorkspacesAlertWidget::class);
    Livewire::test(PagesInWorkspacesAlertWidget::class, ['resource' => PageResource::class])
        ->assertSee($said)
        ->assertSee(WorkspaceResource::getUrl('compare', ['record' => $workspace->id]), false);
    Livewire::test(ListPages::class)->assertOk()->assertSeeLivewire(PagesInWorkspacesAlertWidget::class); // @phpstan-ignore method.notFound

    test()->actingAs(User::factory()->create());
    Livewire::test(PagesInWorkspacesAlertWidget::class, ['resource' => PageResource::class])->assertDontSee('Arrivals');
});

it('leads to the workspace pages wait in, also after workspaces were switched off', function (): void {
    $this->setWorkspacesEnabled(true);
    [$session] = arrivalImport();
    $before = DescribeImportDestinationAction::run($session);
    $this->setWorkspacesEnabled(false);
    $destination = DescribeImportDestinationAction::run($session);

    expect($destination?->message)->toBe($before?->message)
        ->and($destination?->url)->toBe($before?->url)->not->toBeNull();
    Livewire::test(PagesInWorkspacesAlertWidget::class, ['resource' => PageResource::class])->assertDontSee('Arrivals');
});

it('writes an import that was checked while workspaces were off to Pages, also after they were switched on', function (): void {
    $this->setWorkspacesEnabled(false);
    $target = resolve(PageImportTargetResolver::class)->create('Early');
    $session = new ImportSession;
    $session->forceFill(['target_type' => $target->type, 'target_label' => $target->label]);
    $this->setWorkspacesEnabled(true);

    $resolved = resolve(PageImportTargetResolver::class)->resolve($session);

    expect([$resolved->type, $resolved->id])->toBe(['live', null]);
});
