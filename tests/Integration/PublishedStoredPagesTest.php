<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

function storedPageShowing(Model $shown, string $path, ?string $url = null): string
{
    $domain = SiteDomain::query()->first() ?? SiteDomain::factory()->site(Site::factory()->create())->create();
    $url ??= 'https://stored.example/' . $path;

    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/' . $path,
        'site_id' => $domain->site_id,
        'site_domain_id' => $domain->id,
        'cacheable_type' => $shown->getMorphClass(),
        'cacheable_id' => $shown->getKey(),
    ]);

    return $url;
}

/** @return list<string> */
function storedPages(): array
{
    return array_values(array_filter(CachedModelUrl::query()->orderBy('url')->pluck('url')->unique()->all(), is_string(...)));
}

it('clears the stored pages that show a page when its draft is published, and no others', function (): void {
    $page = Page::factory()->create(['name' => 'Live name']);
    $otherPage = Page::factory()->create();
    $workspace = Workspace::factory()->approved()->create();
    (new CopyOnWriteAction)->cloneForEdit($page->fresh()->fill(['name' => 'Published name']), $workspace);
    // Visitors keep storing pages while the draft is being written.
    storedPageShowing($page, 'menu');
    $unrelated = storedPageShowing($otherPage, 'unrelated');

    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

    expect(storedPages())->toBe([$unrelated]);
});

it('clears the stored pages that show words approved on their own', function (): void {
    $page = Page::factory()->create();
    $translation = Translation::factory()->translatable($page)->language(Language::factory()->create())->create(['title' => 'Live title']);
    $otherPage = Page::factory()->create();
    $workspace = Workspace::factory()->approved()->create();
    storedPageShowing($translation, 'words');
    storedPageShowing($page, 'owner');
    $unrelated = storedPageShowing($otherPage, 'unrelated');
    (new CopyOnWriteAction)->cloneForEdit($translation->fresh()->fill(['title' => 'Approved title']), $workspace);

    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

    expect(storedPages())->toBe([$unrelated]);
});

it('clears the stored pages that show a row a rollback takes off live', function (): void {
    $page = Page::factory()->create(['name' => 'First name']);
    $otherPage = Page::factory()->create();
    $publish = static function (string $name) use ($page): mixed {
        $workspace = Workspace::factory()->approved()->create();
        $live = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->firstOrFail();
        (new CopyOnWriteAction)->cloneForEdit($live->fill(['name' => $name]), $workspace);

        return (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
    };
    $target = $publish('Second name');
    $publish('Broken name');
    $broken = Page::query()->withoutGlobalScopes()->where('name', 'Broken name')->where('workspace_id', 0)->firstOrFail();
    storedPageShowing($broken, 'broken');
    $unrelated = storedPageShowing($otherPage, 'unrelated');

    (new Rollback)->rollbackTo($target->refresh());

    expect(storedPages())->toBe([$unrelated]);
});

it("clears a page's own stored address, whatever it was recorded against", function (string $step): void {
    $domain = SiteDomain::factory()->site(Site::factory()->create())->create();
    $page = Page::factory()->create(['name' => 'First name', 'site_id' => $domain->site_id]);
    PageUrl::query()->withoutGlobalScopes()->whereMorphedTo('pageable', $page)->delete();
    PageUrl::factory()->page($page)->site(Site::query()->findOrFail($domain->site_id))->language(Language::query()->findOrFail($domain->language_id))->create(['url' => '/own']);
    $otherPage = Page::factory()->create();
    $draft = static function (string $name) use ($page): Workspace {
        $workspace = Workspace::factory()->approved()->create();
        $live = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->firstOrFail();
        (new CopyOnWriteAction)->cloneForEdit($live->fill(['name' => $name]), $workspace);

        return $workspace;
    };
    $publish = static fn (Workspace $workspace): Version => (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
    $second = $publish($draft('Second name'));
    $thirdDraft = $draft('Third name');
    $third = $step === 'publish' ? null : $publish($thirdDraft);

    if ($step === 'roll forward') {
        (new Rollback)->rollbackTo($second->refresh());
    }

    // The steps so far clear stored pages of their own, so these are stored only now.
    CachedModelUrl::query()->delete();
    $ownAddress = PageUrl::query()->where('url', '/own')->with('siteDomain')->sole()->fullUrl();
    // Recorded against another page only, so nothing but its address says whose it is.
    storedPageShowing($otherPage, 'own', $ownAddress);
    $unrelated = storedPageShowing($otherPage, 'unrelated');

    match ($step) {
        'publish' => $publish($thirdDraft),
        'roll back' => (new Rollback)->rollbackTo($second->refresh()),
        default => (new Rollback)->rollbackTo($third?->refresh() ?? $second),
    };

    expect(storedPages())->toBe([$unrelated]);
})->with(['publish', 'roll back', 'roll forward']);

it("clears a page's own stored address when a rollback brings its old words back", function (): void {
    $domain = SiteDomain::factory()->site(Site::factory()->create())->create();
    $page = Page::factory()->create(['site_id' => $domain->site_id]);
    $language = Language::query()->findOrFail($domain->language_id);
    $untouchedPage = Page::factory()->create(['site_id' => $domain->site_id]);
    $words = Translation::factory()->translatable($page)->language($language)->create(['title' => 'First title']);
    Translation::factory()->translatable($untouchedPage)->language($language)->create();
    $approve = static function (string $title) use ($page): Version {
        $workspace = Workspace::factory()->approved()->create();
        $live = Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $page)->where('workspace_id', 0)->sole();
        (new CopyOnWriteAction)->cloneForEdit($live->fill(['title' => $title]), $workspace);

        return (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
    };
    $second = $approve('Second title');
    $approve('Third title');
    storedPageShowing($page, 'owner');
    $untouched = storedPageShowing($untouchedPage, 'untouched');

    (new Rollback)->rollbackTo($second->refresh());

    expect(Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $page)->where('workspace_id', 0)->sole()->title)->toBe('Second title')
        ->and($words->fresh())->toBeNull()
        ->and(storedPages())->toBe([$untouched]);
});

it("clears a page's own stored address when a rollback finds it deleted, or live twice", function (string $found): void {
    $domain = SiteDomain::factory()->site(Site::factory()->create())->create();
    $page = Page::factory()->create(['name' => 'First name', 'site_id' => $domain->site_id]);
    PageUrl::query()->withoutGlobalScopes()->whereMorphedTo('pageable', $page)->delete();
    PageUrl::factory()->page($page)->site(Site::query()->findOrFail($domain->site_id))->language(Language::query()->findOrFail($domain->language_id))->create(['url' => '/own']);
    $ownAddress = PageUrl::query()->where('url', '/own')->with('siteDomain')->sole()->fullUrl();
    $otherPage = Page::factory()->create();
    $livePages = static fn (): Builder => Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at');
    $publish = static function (string $name) use ($livePages): Version {
        $workspace = Workspace::factory()->approved()->create();
        (new CopyOnWriteAction)->cloneForEdit($livePages()->firstOrFail()->fill(['name' => $name]), $workspace);

        return (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
    };
    $second = $publish('Second name');

    if ($found === 'deleted') {
        $otherWorkspace = Workspace::factory()->approved()->create();
        (new CopyOnWriteAction)->cloneForEdit(Page::factory()->create()->fill(['name' => 'Another release']), $otherWorkspace);
        (new Publisher)->publish($otherWorkspace, bypassWindow: true, bypassChecks: true);
        $livePages()->sole()->delete();
    } else {
        // Older versions left both copies live after rolling back and forward.
        $publish('Third name');
        Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('name', 'Second name')->update(['deleted_at' => null]);
    }

    CachedModelUrl::query()->delete();
    storedPageShowing($otherPage, 'own', $ownAddress);
    $unrelated = storedPageShowing($otherPage, 'unrelated');

    (new Rollback)->rollbackTo($second->refresh());

    expect($livePages()->pluck('name')->all())->toBe(['Second name'])
        ->and(storedPages())->toBe([$unrelated]);
})->with(['deleted', 'live twice']);

it('clears the stored pages of a page when a rollback takes words off it', function (): void {
    $page = Page::factory()->create(['name' => 'First name']);
    $workspace = Workspace::factory()->approved()->create();
    (new CopyOnWriteAction)->cloneForEdit($page->fresh()->fill(['name' => 'Second name']), $workspace);
    $second = (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);
    $live = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
    $wordsOnly = Workspace::factory()->approved()->create();
    Translation::factory()->translatable($live)->language(Language::factory()->create())->create(['title' => 'Added words', 'workspace_id' => $wordsOnly->id]);
    (new Publisher)->publish($wordsOnly, bypassWindow: true, bypassChecks: true);
    CachedModelUrl::query()->delete();
    storedPageShowing($live, 'owner');

    (new Rollback)->rollbackTo($second->refresh());

    expect(Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $live)->whereNull('deleted_at')->where('workspace_id', 0)->exists())->toBeFalse()
        ->and(storedPages())->toBe([]);
});

it('publishes when HTML Cache is not installed', function (): void {
    $page = Page::factory()->create(['name' => 'Live name']);
    $workspace = Workspace::factory()->approved()->create();
    (new CopyOnWriteAction)->cloneForEdit($page->fresh()->fill(['name' => 'Published name']), $workspace);
    $stored = storedPageShowing($page, 'kept');
    CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName, false);

    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

    expect(Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->value('name'))->toBe('Published name')
        ->and(storedPages())->toBe([$stored]);
});
