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
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\RetryImportSessionAction;
use Capell\MigrationAssistant\Data\SourceKeyImportResult;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\PublishingStudio\Actions\DiscardPublishingStudioAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\WordPressImporter\Providers\WordPressImporterServiceProvider;
use Capell\WordPressImporter\Tests\Fixtures\StaticWordPressMediaHostResolver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Http::fake([
        'https://old.example.test/uploads/door.png' => Http::response((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true), 200, ['Content-Type' => 'image/png']),
        'https://old.example.test/uploads/prices.pdf' => Http::response('%PDF-1.4 prices', 200, ['Content-Type' => 'application/pdf']),
    ]);
    app()->instance(ResolvesHostAddresses::class, new StaticWordPressMediaHostResolver(['old.example.test' => ['93.184.216.34']]));
    CapellCore::forcePackageInstalled(WordPressImporterServiceProvider::$packageName);
    app()->register(WordPressImporterServiceProvider::class);
    // Its last steps run only for a package that the site records as installed.
    CapellCore::markPackageInstalled(WordPressImporterServiceProvider::$packageName);
    WorkspaceContext::clear();

    $language = Language::factory()->create();
    $this->site = Site::factory()->language($language)->withTranslations($language)->create();
    $this->layout = Layout::factory()->site($this->site)->create();
    $this->type = Blueprint::factory()->page()->create();
    $this->owner = User::factory()->create(['name' => 'Olga Owner']);
    $this->owner->assignRole(Role::findOrCreate('super_admin', 'web'));
});

afterEach(fn () => WorkspaceContext::clear());

function approvalOwner(): User
{
    return User::query()->where('name', 'Olga Owner')->sole();
}

function approvalSite(): Site
{
    return Site::query()->sole();
}

/** @param  array<int, array{title: string, words: string, status?: string, file?: string}>  $posts  by their number on the old site */
function approvalExport(array $posts): string
{
    $items = '';

    foreach ($posts as $id => $post) {
        $status = $post['status'] ?? 'publish';
        $file = isset($post['file']) ? "<item><title>File</title><wp:post_id>9{$id}</wp:post_id><wp:post_type>attachment</wp:post_type><wp:post_parent>{$id}</wp:post_parent><wp:attachment_url>{$post['file']}</wp:attachment_url></item>" : '';
        $items .= <<<XML
            <item>
                <title>{$post['title']}</title><link>https://old.example.test/2019/05/old-{$id}/</link>
                <content:encoded><![CDATA[{$post['words']}]]></content:encoded>
                <wp:post_id>{$id}</wp:post_id><wp:post_name>new-{$id}</wp:post_name><wp:post_type>post</wp:post_type>
                <wp:status>{$status}</wp:status><wp:post_date>2026-05-01 12:00:00</wp:post_date>
            </item>
            {$file}
            XML;
    }

    return '<?xml version="1.0" encoding="UTF-8" ?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>The old site</title><wp:wxr_version>1.2</wp:wxr_version><wp:base_blog_url>https://old.example.test</wp:base_blog_url>' . $items . '</channel></rss>';
}

/**
 * @param  array<int, array{title: string, words: string, status?: string, file?: string}>  $posts
 * @return array{int, string} the exit code, and what the command said on one line
 */
function approvalImport(array $posts, string $updateFields = '', ?User $person = null): array
{
    $path = tempnam(sys_get_temp_dir(), 'approval-wxr-');
    File::put($path, approvalExport($posts));
    // A command has nobody signed in.
    auth()->logout();

    try {
        $exit = Artisan::call('wordpress-importer:import', [
            'path' => $path, '--execute' => true, '--site-id' => approvalSite()->id, '--layout-id' => Layout::query()->sole()->id,
            '--type-id' => Blueprint::query()->where('type', 'page')->latest('id')->firstOrFail()->id, '--actor-id' => ($person ?? approvalOwner())->id, '--update-fields' => $updateFields,
        ]);
    } finally {
        File::delete($path);
    }

    return [$exit, trim((string) preg_replace('/\s+/', ' ', Artisan::output()))];
}

/** The import of two posts, one at a time, of which the second fails the first time. */
function approvalHalfImport(?User $person = null): ImportSession
{
    config()->set('wordpress-importer.spool.chunk_rows', 1);
    $fail = true;
    Page::creating(static function (Page $page) use (&$fail): void {
        if ($fail && $page->name === 'Second post') {
            $fail = false;

            throw new RuntimeException('The database went away.');
        }
    });

    [$exit, $said] = approvalImport([21 => ['title' => 'First post', 'words' => '<p>One.</p>'], 22 => ['title' => 'Second post', 'words' => '<p>Two.</p>']], person: $person);
    expect($exit)->toBe(1)
        ->and($said)->toContain('The database went away.');
    $session = ImportSession::query()->latest('id')->firstOrFail();
    expect($session->status)->toBe(ImportSessionStatus::Failed)
        ->and(approvalPages('Second post'))->toBe([]);

    return $session;
}

function approvalRetry(ImportSession $session): ImportSession
{
    auth()->logout();
    RetryImportSessionAction::run($session);

    return $session->refresh();
}

/** @return list<int> the workspace of each page of that name, 0 for one that is live */
function approvalPages(string $name): array
{
    return array_values(Page::query()->withoutGlobalScopes()->where('name', $name)->orderBy('id')->pluck('workspace_id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all());
}

function approvalLiveWords(string $name): string
{
    $page = Page::query()->withoutGlobalScopes()->where('name', $name)->where('workspace_id', 0)->whereNull('deleted_at')->sole();

    $words = Translation::query()->withoutGlobalScopes()->where('workspace_id', 0)->whereNull('deleted_at')->where('translatable_id', $page->id)->where('translatable_type', $page->getMorphClass())->sole()->content;

    return is_string($words) ? $words : '';
}

function approvalPublish(Workspace $workspace): void
{
    $workspace->refresh()->submitForApproval(approvalOwner());
    $workspace->refresh()->approve(approvalOwner());
    resolve(Publisher::class)->publish($workspace->refresh(), approvalOwner());
    WorkspaceContext::clear();
}

it('adds nothing to a workspace that left the open state, and says what to do', function (string $state): void {
    // Bug caught: a retry wrote the pages that were missing into the approved workspace, and they went live unseen.
    $session = approvalHalfImport();
    // As a worker leaves it that was stopped between two parts of the file.
    $session->forceFill(['result_summary' => [
        ...($session->result_summary ?? []), 'errors' => [], 'structured_errors' => [],
        'wordpress_checkpoint' => ['next_chunk_index' => 1, 'total_chunks' => 2, 'active_chunk_index' => 1],
    ]])->save();
    $workspace = Workspace::query()->sole();
    $workspace->submitForApproval($this->owner);

    if ($state !== 'in review') {
        $workspace->refresh()->approve($this->owner);
    }

    if ($state === 'published') {
        resolve(Publisher::class)->publish($workspace->refresh(), $this->owner);
        WorkspaceContext::clear();
    }

    $status = $workspace->refresh()->status;
    $session = approvalRetry($session);

    expect(approvalPages('Second post'))->toBe([])
        ->and($session->status)->toBe(ImportSessionStatus::Failed)
        ->and($session->failure_reason)->toBe(__('capell-publishing-studio::import.' . ($state === 'in review' ? 'retry_in_review' : 'retry_closed'), [
            'workspace' => $workspace->name,
            'status' => $status->getLabel(),
            'request' => __('capell-admin::workspace.actions.request_changes'),
        ]))
        ->and($workspace->refresh()->status)->toBe($status);
})->with(['in review', 'approved', 'published']);

it('goes on in the same workspace while that is open, also after changes were asked for', function (): void {
    $session = approvalHalfImport();
    $workspace = Workspace::query()->sole();
    $workspace->submitForApproval($this->owner);
    $workspace->refresh()->requestChanges($this->owner, 1, 'The import is not finished.');
    expect($workspace->refresh()->isEditable())->toBeTrue();

    $session = approvalRetry($session);

    expect($session->status)->toBe(ImportSessionStatus::Completed, (string) $session->failure_reason)
        ->and(approvalPages('First post'))->toBe([$workspace->id])
        ->and(approvalPages('Second post'))->toBe([$workspace->id])
        ->and(Workspace::query()->count())->toBe(1);
});

it('puts what is missing into a new workspace when the file is imported again', function (): void {
    // This is what the sentence after a refused retry tells people to do.
    $session = approvalHalfImport();
    $approved = Workspace::query()->sole();
    approvalPublish($approved);
    approvalRetry($session);

    [$exit, $said] = approvalImport([21 => ['title' => 'First post', 'words' => '<p>One.</p>'], 22 => ['title' => 'Second post', 'words' => '<p>Two.</p>']]);
    $new = Workspace::query()->latest('id')->firstOrFail();

    expect($exit)->toBe(0, $said)
        ->and($new->id)->not->toBe($approved->id)
        ->and($new->status)->toBe(WorkspaceStatusEnum::Open)
        ->and(approvalPages('First post'))->toBe([0])
        ->and(approvalPages('Second post'))->toBe([$new->id]);
});

it('does not write into a discarded workspace, and imports everything again into a new one', function (): void {
    $session = approvalHalfImport();
    $discarded = Workspace::query()->sole();
    DiscardPublishingStudioAction::run(Workspace::query()->whereKey($discarded->id)->get(), $this->owner);
    expect($discarded->refresh()->trashed() || $discarded->status === WorkspaceStatusEnum::Abandoned)->toBeTrue();

    $session = approvalRetry($session);
    expect($session->status)->toBe(ImportSessionStatus::Failed)
        ->and($session->failure_reason)->toBe(__('capell-publishing-studio::import.retry_discarded', ['workspace' => $discarded->name]));

    [$exit, $said] = approvalImport([21 => ['title' => 'First post', 'words' => '<p>One.</p>'], 22 => ['title' => 'Second post', 'words' => '<p>Two.</p>']]);
    $new = Workspace::query()->latest('id')->firstOrFail();

    expect($exit)->toBe(0, $said)
        ->and($new->id)->not->toBe($discarded->id)
        ->and(approvalPages('First post'))->toContain($new->id)
        ->and(approvalPages('Second post'))->toBe([$new->id]);
});

it('does not go on for somebody who lost the right since', function (): void {
    $person = User::factory()->create(['name' => 'Ada Page']);
    $role = Role::findOrCreate('import_manager');
    $role->givePermissionTo([Permission::findOrCreate('Create:Workspace', 'web'), Permission::findOrCreate('View:Workspace', 'web')]);
    DB::table('model_has_roles')->insert(['team_id' => $this->site->id, 'role_id' => $role->id, 'model_type' => $person->getMorphClass(), 'model_id' => $person->id]);
    $session = approvalHalfImport($person);
    $role->revokePermissionTo('Create:Workspace');

    $session = approvalRetry($session);

    expect($session->status)->toBe(ImportSessionStatus::Failed)
        ->and($session->failure_reason)->toBe(__('capell-publishing-studio::import.person_refused', ['person' => 'Ada Page']))
        ->and(approvalPages('Second post'))->toBe([]);
});

it('updates a draft and leaves the words that visitors read alone until it is published', function (): void {
    // Bug caught: --update-fields wrote straight to the live page on a site where changes wait for approval.
    approvalImport([31 => ['title' => 'Opening hours', 'words' => '<p>Open on Saturdays.</p>']]);
    approvalPublish(Workspace::query()->sole());

    [$exit, $said] = approvalImport([31 => ['title' => 'Opening hours', 'words' => '<p>Closed on Saturdays. <img src="https://old.example.test/uploads/door.png"></p>', 'file' => 'https://old.example.test/uploads/door.png']], 'content');
    $draft = Workspace::query()->latest('id')->firstOrFail();

    expect($exit)->toBe(0, $said)
        ->and(approvalLiveWords('Opening hours'))->toBe('<p>Open on Saturdays.</p>')
        ->and(data_get(Page::query()->withoutGlobalScopes()->where('workspace_id', 0)->where('name', 'Opening hours')->sole()->meta, 'content'))->toBe('<p>Open on Saturdays.</p>')
        ->and(approvalPages('Opening hours'))->toBe([0, $draft->id]);

    approvalPublish($draft);

    expect(approvalLiveWords('Opening hours'))->toContain('Closed on Saturdays.')
        ->and(approvalLiveWords('Opening hours'))->toContain('door.png')
        ->and(approvalLiveWords('Opening hours'))->not->toContain('old.example.test');
});

it('leaves a page that waits in another workspace to that workspace', function (): void {
    approvalImport([31 => ['title' => 'Opening hours', 'words' => '<p>Open on Saturdays.</p>']]);
    $first = Workspace::query()->sole();
    $first->submitForApproval($this->owner);
    $first->refresh()->approve($this->owner);

    approvalImport([31 => ['title' => 'Opening hours', 'words' => '<p>Closed.</p>']], 'content');

    expect(approvalPages('Opening hours'))->toBe([$first->id])
        ->and(Translation::query()->withoutGlobalScopes()->where('content', 'like', '%Closed.%')->exists())->toBeFalse()
        ->and(data_get(ImportSession::query()->latest('id')->firstOrFail()->result_summary, 'wordpress_field_updates.pages.0.skipped'))->toBe(['content' => 'in_another_draft']);
});

it('never puts words on a public page that the old site has taken back', function (string $status): void {
    // Bug caught: a post made private after the first import had its new words put on the public page.
    approvalImport([31 => ['title' => 'Opening hours', 'words' => '<p>Open on Saturdays.</p>']]);
    approvalPublish(Workspace::query()->sole());

    approvalImport([31 => ['title' => 'Opening hours', 'words' => '<p>The key is under the mat.</p>', 'status' => $status]], 'title,content,excerpt');

    expect(Translation::query()->withoutGlobalScopes()->where('content', 'like', '%under the mat%')->exists())->toBeFalse()
        ->and(approvalLiveWords('Opening hours'))->toBe('<p>Open on Saturdays.</p>')
        ->and(data_get(ImportSession::query()->latest('id')->firstOrFail()->result_summary, 'wordpress_field_updates.pages.0.skipped'))->toBe(['content' => 'not_public']);
})->with(['private', 'draft']);

it('finishes an import whose posts link to a file that is no picture, and names that file', function (): void {
    // Bug caught: the file counted as a download still to come, so no try ever completed the import.
    [$exit, $said] = approvalImport([41 => ['title' => 'Prices', 'words' => '<p><a href="https://old.example.test/uploads/prices.pdf">Prices</a></p>', 'file' => 'https://old.example.test/uploads/prices.pdf']]);
    $session = ImportSession::query()->sole();

    expect($exit)->toBe(0, $said)
        ->and($session->status)->toBe(ImportSessionStatus::Completed)
        ->and($said)->toContain('prices.pdf (Prices)');
});

it('imports for somebody whose role belongs to the one site, with roles per site switched on', function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $person = User::factory()->create(['name' => 'Ada Page']);
    PermissionTeamContext::run($this->site->id, function () use ($person): void {
        $role = Role::findOrCreate('import_manager');
        $role->givePermissionTo([Permission::findOrCreate('Create:Workspace', 'web'), Permission::findOrCreate('View:Workspace', 'web')]);
        $person->assignRole($role);
    }, $person);

    $session = approvalHalfImport($person);
    $session = approvalRetry($session);

    expect($session->status)->toBe(ImportSessionStatus::Completed, (string) $session->failure_reason)
        ->and(approvalPages('Second post'))->toBe([Workspace::query()->sole()->id]);
});

it('asks for approval of what the importers of other systems bring as well', function (): void {
    // Bug caught: they wrote straight to the site, so new pages were public at once and a second import changed live ones.
    $session = ImportSession::query()->create([
        'uuid' => (string) Str::uuid(), 'user_id' => $this->owner->id, 'source_environment' => 'statamic-files', 'target_type' => 'site', 'target_id' => $this->site->id,
        'kind' => ImportSessionKind::SiteImport, 'status' => ImportSessionStatus::Running, 'manifest' => ['source_identity' => str_repeat('a', 64)],
    ]);
    $importer = resolve(SourceKeyImporter::class);
    $attributes = ['site_id' => $this->site->id, 'layout_id' => $this->layout->id, 'blueprint_id' => $this->type->id];
    $page = fn (string $name): SourceKeyImportResult => $importer->import($session, 'page', 'about', ['name' => $name], Page::class, static function (Page $page) use ($attributes, $name): Page {
        $page->forceFill([...$attributes, 'uuid' => $page->uuid ?? (string) Str::uuid(), 'name' => $name, 'visible_from' => now()->subDay()])->save();

        return $page;
    });
    $words = function (string $content, Page $page) use ($importer, $session): SourceKeyImportResult {
        $row = ['title' => 'About', 'content' => $content, 'language_id' => approvalSite()->language_id, 'translatable_type' => $page->getMorphClass(), 'translatable_id' => $page->id];

        return $importer->import($session, 'page-translation', 'about', $row, Translation::class, static function (Translation $translation) use ($row): Translation {
            $translation->forceFill($row)->saveQuietly();

            return $translation;
        });
    };
    $read = static fn (int|string $id): Page => Page::query()->withoutGlobalScopes()->findOrFail($id);

    $first = $page('About us');
    expect($first->outcome)->toBe('created')
        ->and(PublishSentinel::isDraftValue($read($first->targetId)->visible_from))->toBeTrue()
        ->and($words('<p>Old.</p>', $read($first->targetId))->outcome)->toBe('created')
        // What nobody can see yet may change.
        ->and($page('About you')->outcome)->toBe('updated')
        ->and(PublishSentinel::isDraftValue($read($first->targetId)->visible_from))->toBeTrue();

    // Somebody publishes it, and the import keeps its record of what it wrote.
    DB::table('pages')->where('id', $first->targetId)->update(['visible_from' => now()->subHour()]);

    expect($page('About them')->outcome)->toBe('conflict')
        ->and($words('<p>New.</p>', $read($first->targetId))->outcome)->toBe('conflict')
        ->and($read($first->targetId)->name)->toBe('About you')
        ->and(Translation::query()->withoutGlobalScopes()->where('translatable_id', $first->targetId)->where('translatable_type', $read($first->targetId)->getMorphClass())->sole()->content)->toBe('<p>Old.</p>');
});
