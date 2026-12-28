<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\WorkspaceContext;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\UrlManager\Actions\ResolveRedirectRuleAction;
use Capell\UrlManager\Data\RedirectResolutionData;
use Capell\UrlManager\Providers\UrlManagerServiceProvider;
use Capell\WordPressImporter\Providers\WordPressImporterServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

// Redirects are never written inside a transaction, so this test commits, in a database of its own.
uses(UsesIsolatedMigrationDatabase::class);

it('leads the old addresses to the pages once the workspace is published, and not before', function (): void {
    // Bug caught: the redirects were made during the import, for pages that nobody outside could open yet.
    Storage::fake('local');

    foreach (['2026_05_31_000001_create_url_manager_redirect_rules_table', '2026_07_30_000001_add_normalized_scope_keys_to_url_manager_redirect_rules_table'] as $migration) {
        (require dirname(__DIR__, 3) . '/url-manager/database/migrations/' . $migration . '.php')->up();
    }

    foreach ([UrlManagerServiceProvider::class, WordPressImporterServiceProvider::class] as $provider) {
        CapellCore::forcePackageInstalled($provider::$packageName);
        app()->register($provider);
        CapellCore::markPackageInstalled($provider::$packageName);
    }

    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->withTranslations($language)->create();
    $owner = User::factory()->create();
    $owner->assignRole(Role::findOrCreate('super_admin', 'web'));
    $item = static fn (int $id, string $title, string $link, string $status = 'publish'): string => <<<XML
        <item>
            <title>{$title}</title><link>https://old.example.test{$link}</link>
            <content:encoded><![CDATA[<p>Here now.</p>]]></content:encoded>
            <wp:post_id>{$id}</wp:post_id><wp:post_name>new-{$id}</wp:post_name><wp:post_type>post</wp:post_type><wp:status>{$status}</wp:status><wp:post_date>2026-05-01 12:00:00</wp:post_date>
        </item>
        XML;
    $path = tempnam(sys_get_temp_dir(), 'old-addresses-');
    File::put($path, '<?xml version="1.0" encoding="UTF-8" ?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>The old site</title><wp:wxr_version>1.2</wp:wxr_version><wp:base_blog_url>https://old.example.test</wp:base_blog_url>'
        . $item(51, 'Moved post', '/2019/05/moved/')
        . $item(52, 'Closed post', '/2019/05/closed/', 'private')
        . $item(53, 'Plain post', '/?p=53')
        . '</channel></rss>');
    $leadsTo = static function (string $old) use ($site, $language): ?string {
        $found = ResolveRedirectRuleAction::run(requestUrl: $old, siteId: $site->id, languageId: $language->id, recordHit: false);

        return $found instanceof RedirectResolutionData ? $found->targetUrl : null;
    };

    while (DB::transactionLevel() > 0) {
        DB::commit();
    }

    $exit = Artisan::call('wordpress-importer:import', [
        'path' => $path, '--execute' => true, '--site-id' => $site->id, '--layout-id' => Layout::factory()->site($site)->create()->id,
        '--type-id' => Blueprint::factory()->page()->create()->id, '--actor-id' => $owner->id,
    ]);
    File::delete($path);
    $workspace = Workspace::query()->sole();

    expect($exit)->toBe(0, Artisan::output())
        ->and($leadsTo('/2019/05/moved'))->toBeNull();

    $workspace->submitForApproval($owner);
    $workspace->refresh()->approve($owner);
    expect($leadsTo('/2019/05/moved'))->toBeNull();

    resolve(Publisher::class)->publish($workspace->refresh(), $owner);
    WorkspaceContext::clear();

    expect($leadsTo('/2019/05/moved'))->toBe('/moved-post')
        // Nobody outside can open this one.
        ->and($leadsTo('/2019/05/closed'))->toBeNull()
        // Its old address was the home page with a number behind it.
        ->and($leadsTo('/'))->toBeNull()
        ->and(data_get(ImportSession::query()->sole()->result_summary, 'wordpress_permalink_redirects.created'))->toBe(1);
});
