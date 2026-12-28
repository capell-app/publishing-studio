<?php

declare(strict_types=1);

use Capell\Core\Contracts\Security\ResolvesHostAddresses;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\Imports\ExecuteExternalPageImportAction;
use Capell\MigrationAssistant\Data\ExternalImportPreview;
use Capell\MigrationAssistant\Data\ExternalPageImportTargetData;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\PublishingStudio\Enums\WorkspaceKindEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\WordPressImporter\Providers\WordPressImporterServiceProvider;
use Capell\WordPressImporter\Tests\Fixtures\StaticWordPressMediaHostResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Http::fake(['https://old.example.test/uploads/door.png' => Http::response((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true), 200, ['Content-Type' => 'image/png'])]);
    app()->instance(ResolvesHostAddresses::class, new StaticWordPressMediaHostResolver(['old.example.test' => ['93.184.216.34']]));
    CapellCore::forcePackageInstalled(WordPressImporterServiceProvider::$packageName);
    app()->register(WordPressImporterServiceProvider::class);
});

/** @return array{int, string} the exit code, and what the command said on one line */
function workspaceWordPressImport(User $person, Site $site): array
{
    $path = tempnam(sys_get_temp_dir(), 'workspace-wxr-');
    File::put($path, <<<'XML'
        <?xml version="1.0" encoding="UTF-8" ?>
        <rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/">
            <channel>
                <title>The old site</title>
                <wp:wxr_version>1.2</wp:wxr_version>
                <item>
                    <title>Opening hours</title>
                    <content:encoded><![CDATA[<p>Open on Saturdays.</p><p><img src="https://old.example.test/uploads/door.png" alt="The door"></p>]]></content:encoded>
                    <wp:post_id>11</wp:post_id><wp:post_name>opening-hours</wp:post_name><wp:post_type>page</wp:post_type>
                    <wp:status>publish</wp:status><wp:post_date>2026-05-01 12:00:00</wp:post_date>
                </item>
                <item>
                    <title>Door</title><wp:post_id>14</wp:post_id><wp:post_type>attachment</wp:post_type><wp:post_parent>11</wp:post_parent>
                    <wp:attachment_url>https://old.example.test/uploads/door.png</wp:attachment_url>
                </item>
                <item>
                    <title>Not ready yet</title>
                    <content:encoded><![CDATA[<p>Half a sentence.</p>]]></content:encoded>
                    <wp:post_id>12</wp:post_id><wp:post_name>not-ready-yet</wp:post_name><wp:post_type>post</wp:post_type>
                    <wp:status>draft</wp:status><wp:post_date>2026-05-02 12:00:00</wp:post_date>
                </item>
                <item>
                    <title>For us only</title>
                    <content:encoded><![CDATA[<p>The key is under the mat.</p>]]></content:encoded>
                    <wp:post_id>13</wp:post_id><wp:post_name>for-us-only</wp:post_name><wp:post_type>post</wp:post_type>
                    <wp:status>private</wp:status><wp:post_date>2026-05-03 12:00:00</wp:post_date>
                </item>
            </channel>
        </rss>
        XML);
    // A command has nobody signed in.
    auth()->logout();

    try {
        $exit = Artisan::call('wordpress-importer:import', [
            'path' => $path,
            '--execute' => true,
            '--site-id' => $site->id,
            '--layout-id' => Layout::factory()->site($site)->create()->id,
            '--type-id' => Blueprint::factory()->page()->create()->id,
            '--actor-id' => $person->id,
        ]);
    } finally {
        File::delete($path);
    }

    return [$exit, trim((string) preg_replace('/\s+/', ' ', Artisan::output()))];
}

function workspaceImportOwner(): User
{
    $owner = User::factory()->create(['name' => 'Olga Owner']);
    $owner->assignRole(Role::findOrCreate('super_admin', 'web'));

    return $owner;
}

function workspaceImportedPage(string $name): Page
{
    return Page::query()->withoutGlobalScopes()->where('name', $name)->sole();
}

function workspaceImportSite(): Site
{
    $language = Language::factory()->create();

    return Site::factory()->language($language)->withTranslations($language)->create();
}

it('imports a WordPress export into a workspace of the person it runs for, and leaves what was closed closed', function (): void {
    // Bug caught: the workspace asked for the signed-in user, and a command has none, so the import was refused for everybody.
    $owner = workspaceImportOwner();
    $site = workspaceImportSite();

    [$exit, $said] = workspaceWordPressImport($owner, $site);

    $workspace = Workspace::query()->sole();

    expect($exit)->toBe(0, $said)
        ->and($workspace->kind)->toBe(WorkspaceKindEnum::Import)
        ->and($workspace->created_by)->toBe($owner->id)
        ->and(Page::query()->withoutGlobalScopes()->where('site_id', $site->id)->distinct()->pluck('workspace_id')->all())->toBe([$workspace->id])
        ->and(PublishSentinel::isDraftValue(workspaceImportedPage('Opening hours')->visible_from))->toBeFalse()
        ->and(PublishSentinel::isDraftValue(workspaceImportedPage('Not ready yet')->visible_from))->toBeTrue()
        ->and(PublishSentinel::isDraftValue(workspaceImportedPage('For us only')->visible_from))->toBeTrue()
        ->and(ImportSession::query()->sole()->user_id)->toBe($owner->id);
});

it('shows visitors the picture from this site, not from the old one', function (): void {
    // Bug caught: only a copy of the text in the page's details got the new address. The text that visitors read kept
    // the old one, so its pictures would have gone with the old site.
    $owner = workspaceImportOwner();
    $site = workspaceImportSite();

    [$exit, $said] = workspaceWordPressImport($owner, $site);

    $page = workspaceImportedPage('Opening hours');
    $content = Translation::query()->withoutGlobalScopes()->where('translatable_id', $page->id)->where('translatable_type', $page->getMorphClass())->sole()->content;

    expect($exit)->toBe(0, $said)
        ->and($content)->toContain('Open on Saturdays.')
        ->and($content)->toContain('door.png')
        ->and($content)->not->toContain('old.example.test')
        ->and($content)->toBe(data_get($page->meta, 'content'));
});

it('refuses in one sentence when the person may not create a workspace, and imports nothing', function (): void {
    $person = User::factory()->create(['name' => 'Ada Page']);
    $site = workspaceImportSite();
    DB::table('model_has_roles')->insert(['team_id' => $site->id, 'role_id' => Role::findOrCreate('site_editor')->id, 'model_type' => $person->getMorphClass(), 'model_id' => $person->id]);

    [$exit, $said] = workspaceWordPressImport($person, $site);

    expect($exit)->toBe(1)
        ->and($said)->toContain(__('capell-publishing-studio::import.person_refused', ['person' => 'Ada Page']))
        ->and($said)->not->toContain('Exception')
        ->and($said)->not->toContain('.php')
        ->and(Workspace::query()->count())->toBe(0)
        ->and(ImportSession::query()->count())->toBe(0)
        ->and(Page::query()->withoutGlobalScopes()->where('site_id', $site->id)->count())->toBe(0);
});

it('imports for somebody who is no administrator and may create workspaces, but not on a site of others', function (bool $worksThere): void {
    $site = workspaceImportSite();
    $person = User::factory()->create(['name' => 'Ada Page']);
    $role = Role::findOrCreate('import_manager');
    $role->givePermissionTo([Permission::findOrCreate('Create:Workspace', 'web'), Permission::findOrCreate('View:Workspace', 'web')]);
    DB::table('model_has_roles')->insert(['team_id' => ($worksThere ? $site : Site::factory()->create())->id, 'role_id' => $role->id, 'model_type' => $person->getMorphClass(), 'model_id' => $person->id]);

    [$exit, $said] = workspaceWordPressImport($person, $site);

    expect($exit)->toBe($worksThere ? 0 : 1, $said)
        ->and(Workspace::query()->count())->toBe($worksThere ? 1 : 0)
        ->and(auth()->check())->toBeFalse();

    if (! $worksThere) {
        expect($said)->toContain(__('migration-assistant::imports.external_target_site_not_authorized'));
    }
})->with(['works on the site' => true, 'works on another' => false]);

it('does not let the right of whoever is signed in stand in for the person named', function (): void {
    $person = User::factory()->create(['name' => 'Ada Page']);
    $site = workspaceImportSite();
    DB::table('model_has_roles')->insert(['team_id' => $site->id, 'role_id' => Role::findOrCreate('site_editor')->id, 'model_type' => $person->getMorphClass(), 'model_id' => $person->id]);
    test()->actingAsAdmin();
    $admin = auth()->user();

    expect(fn () => ExecuteExternalPageImportAction::run(
        new ExternalImportPreview(target: 'page', creates: 1, skips: 0, rows: [['row' => 1, 'action' => 'create', 'attributes' => ['name' => 'Old post']]]),
        new ExternalPageImportTargetData(
            siteId: $site->id,
            layoutId: Layout::factory()->site($site)->create()->id,
            blueprintId: Blueprint::factory()->page()->create()->id,
            languageId: $site->language_id,
        ),
        actor: $person,
    ))->toThrow(AuthorizationException::class, 'Ada Page');
    expect(Workspace::query()->count())->toBe(0)
        ->and(auth()->user())->toBe($admin);
});
