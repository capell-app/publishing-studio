<?php

declare(strict_types=1);

use Capell\Core\Actions\CreateSiteAction;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\RollbackPublishingReleaseAction;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Approvals\RecordReviewDecisionAction;
use Capell\PublishingStudio\Approvals\ReviewPolicyResolver;
use Capell\PublishingStudio\Enums\PublishingRevisionEventEnum;
use Capell\PublishingStudio\Enums\PublishingStudioPermission;
use Capell\PublishingStudio\Enums\ReviewDecisionEnum;
use Capell\PublishingStudio\Models\PublishingRevision;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\WorkspaceRegistry;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

/** @param list<int> $languageIds */
function publishMultilingualRollbackEdition(Page $page, User $author, User $reviewer, array $languageIds, string $copy): Version
{
    $saved = SaveRecordDraftAction::run(
        $page,
        ['name' => $copy],
        $author,
        saveRelationships: static function (Model $draft, Workspace $workspace) use ($page, $languageIds, $copy): void {
            foreach ($page->translations()->whereIn('language_id', $languageIds)->get() as $translation) {
                $translation->content = $copy;
                resolve(CopyOnWriteAction::class)->cloneForEdit($translation, $workspace);
            }
        },
    );
    $workspace = $saved->workspace;
    $workspace->submitForApproval($author);
    foreach (resolve(ReviewPolicyResolver::class)->resolve($workspace) as $requirement) {
        $assignment = $workspace->reviewAssignments()->create([
            'reviewer_type' => $reviewer->getMorphClass(),
            'reviewer_id' => $reviewer->getKey(),
            'required_for' => $requirement->requiredFor,
        ]);
        RecordReviewDecisionAction::run($assignment, ReviewDecisionEnum::Approved, $reviewer);
    }

    return (new Publisher)->publish($workspace->refresh(), $reviewer);
}

/** @return array<class-string<Model>, list<array<string, mixed>>> */
function multilingualRollbackDatabaseSnapshot(): array
{
    $snapshot = [];
    foreach (array_unique([...WorkspaceRegistry::modelClasses(), Version::class, PublishingRevision::class]) as $class) {
        $model = new $class;
        $rows = [];
        foreach (DB::table($model->getTable())->orderBy($model->getKeyName())->get() as $row) {
            $rows[] = get_object_vars($row);
        }

        $snapshot[$class] = $rows;
    }

    return $snapshot;
}

function expectPublishedWorkspaceShadowClaimsReleased(Version $version): void
{
    foreach (WorkspaceRegistry::modelClasses() as $class) {
        $model = new $class;
        if (DB::getSchemaBuilder()->hasColumn($model->getTable(), 'shadowed_by_workspace_id')) {
            expect($class::query()->withoutGlobalScopes()
                ->where('shadowed_by_workspace_id', $version->getAttribute('source_workspace_id'))->exists())->toBeFalse();
        }
    }
}

it('restores covered and inherited translations through a complete release rollback after two publishes', function (bool $coverFrench, bool $failLate): void {
    $this->freezeTime();
    $registered = WorkspaceRegistry::modelClasses();
    expect($registered)->toContain(Page::class, Translation::class, PageUrl::class)
        ->and(count($registered))->toBeGreaterThan(3);
    config(['capell.publishing-studio.review_policy' => ['default' => ['minimum' => 1], 'content_types' => []]]);
    $author = $this->createUser();
    $reviewer = $this->createUserWithPermission([
        Permission::findOrCreate(PublishingStudioPermission::ApproveWorkspace->value, 'web'),
        Permission::findOrCreate(PublishingStudioPermission::RollbackWorkspace->value, 'web'),
    ]);
    $english = Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English', 'locale' => 'en_GB', 'status' => true, 'default' => true]);
    $french = Language::query()->firstOrCreate(['code' => 'fr'], ['name' => 'French', 'locale' => 'fr_FR', 'status' => true, 'default' => false]);
    $languages = collect([$english, $french]);
    $site = Site::factory()->state(['language_id' => $english->id])->withTranslations($languages)->create();
    $domainsBefore = $site->siteDomains()->get()->map->getAttributes()->all();
    CreateSiteAction::run($site->name, $site->getSiteDomainUrl($english), $english, $languages);
    $site->load('languages');
    expect($site->languages->modelKeys())->toEqualCanonicalizing([$english->id, $french->id])
        ->and($site->siteDomains()->get()->map->getAttributes()->all())->toBe($domainsBefore);
    $page = Page::factory()->site($site)->withTranslations($languages, ['title' => 'Fieldnotes', 'content' => 'Original copy'])->create();
    SetupPageUrlsAction::run($page);
    $unrelated = Page::factory()->site($page->site)->withTranslations($languages, ['title' => 'Unrelated', 'content' => 'Unrelated copy'])->create();
    SetupPageUrlsAction::run($unrelated);
    $siteBefore = $site->refresh()->getAttributes();
    $languagesBefore = $languages->map(static fn (Language $language): array => $language->refresh()->getAttributes())->all();
    $unrelatedBefore = $unrelated->refresh()->getAttributes();
    $unrelatedTranslations = $unrelated->translations()->get()->map->getAttributes()->all();

    $foreignPage = Page::factory()->site($site)->withTranslations($languages, ['title' => 'Active foreign draft', 'content' => 'Preserved foreign content'])->create();
    SetupPageUrlsAction::run($foreignPage);
    $foreignDraft = SaveRecordDraftAction::run($foreignPage, ['name' => 'Pending foreign revision'], $author);
    $foreignBefore = $foreignPage->refresh()->getAttributes();

    $target = publishMultilingualRollbackEdition($page, $author, $reviewer, [$english->id, $french->id], 'Baseline copy');
    expectPublishedWorkspaceShadowClaimsReleased($target);
    expect($foreignPage->refresh()->getAttributes())->toBe($foreignBefore)
        ->and($foreignPage->getAttribute('shadowed_by_workspace_id'))->toBe($foreignDraft->workspace->id);
    $baselinePage = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
    $baselineTranslations = $baselinePage->translations()->get()->keyBy('language_id');
    $baselineEnglish = publishingStudioTestInstance($baselineTranslations->get($english->id), Translation::class);
    $baselineFrench = publishingStudioTestInstance($baselineTranslations->get($french->id), Translation::class);
    $baselineIds = $baselineTranslations->modelKeys();
    $siteDomain = $site->siteDomains()->firstOrFail();
    expect($siteDomain->hasAttribute('uuid'))->toBeFalse()
        ->and($target->manifestIdsFor(SiteDomain::class))->toContain($siteDomain->id);
    $baselineUrls = PageUrl::query()->withoutGlobalScopes()->where('pageable_type', $baselinePage->getMorphClass())->where('pageable_id', $baselinePage->id)->pluck('id')->all();
    expect($baselineUrls)->not->toBeEmpty();
    $targetManifest = $target->manifest;
    $second = publishMultilingualRollbackEdition(
        $baselinePage,
        $author,
        $reviewer,
        $coverFrench ? [$english->id, $french->id] : [$english->id],
        'Revised copy',
    );
    expectPublishedWorkspaceShadowClaimsReleased($second);
    expect($foreignPage->refresh()->getAttributes())->toBe($foreignBefore);
    $newPage = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
    $newTranslationIds = [];
    foreach ($newPage->translations()->get() as $translation) {
        $newTranslationIds[] = publishingStudioTestInstance($translation, Translation::class)->id;
    }

    expect($target->manifest)->toHaveKeys($registered)
        ->and($target->manifestIdsFor(Translation::class))->toContain(...$baselineIds)
        ->and(Translation::query()->withoutGlobalScopes()->whereKey($baselineEnglish->id)->value('deleted_at'))->not->toBeNull();
    if (! $coverFrench) {
        expect(Translation::query()->withoutGlobalScopes()->whereKey($baselineFrench->id)->value('translatable_id'))->toBe($newPage->id);
    }

    $revision = PublishingRevision::query()->where('version_id', $target->id)->where('revisionable_type', Page::class)->firstOrFail();
    $publishedManifests = Version::query()->whereIn('id', [$target->id, $second->id])->pluck('manifest', 'id')->all();
    $before = multilingualRollbackDatabaseSnapshot();
    $armed = $failLate;
    $wrappedVersions = DB::connection()->getQueryGrammar()->wrapTable((new Version)->getTable());
    DB::listen(static function (QueryExecuted $event) use (&$armed, $wrappedVersions): void {
        if ($armed && str_contains($event->sql, "insert into {$wrappedVersions}")) {
            throw new RuntimeException('Late rollback audit insertion failure');
        }
    });
    try {
        if ($failLate) {
            expect(fn (): Version => RollbackPublishingReleaseAction::run($revision, $reviewer, 'Recover multilingual baseline'))
                ->toThrow(RuntimeException::class, 'Late rollback audit insertion failure');
            expect(multilingualRollbackDatabaseSnapshot())->toBe($before)
                ->and(Version::liveId())->toBe($second->id);
        } else {
            $rollback = RollbackPublishingReleaseAction::run($revision, $reviewer, 'Recover multilingual baseline');
            expect(Version::liveId())->toBe($target->id)
                ->and($rollback->rollback_of_version_id)->toBe($target->id)
                ->and($target->refresh()->manifest)->toBe($targetManifest);
            foreach (WorkspaceRegistry::modelClasses() as $class) {
                $model = new $class;
                $query = $class::query()->withoutGlobalScopes()->where('workspace_id', 0);
                if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
                    $query->whereNull('deleted_at');
                }

                expect($query->orderBy($model->getKeyName())->pluck($model->getKeyName())->all())
                    ->toEqualCanonicalizing($target->manifestIdsFor($class));
            }

            $restored = Translation::query()->withoutGlobalScopes()->whereIn('id', $baselineIds)->get();
            expect($restored)->toHaveCount(2);
            foreach ($restored as $translation) {
                expect($translation->translatable_id)->toBe($baselinePage->id)
                    ->and($translation->getAttribute('workspace_id'))->toBe(0)
                    ->and($translation->getAttribute('shadowed_by_workspace_id'))->toBe(0)
                    ->and($translation->deleted_at)->toBeNull()
                    ->and($translation->content)->toBe('Baseline copy');
            }

            // Rows the undone release put live leave live but stay recoverable for a roll-forward.
            expect(Translation::query()->withoutGlobalScopes()->whereIn('id', array_diff($newTranslationIds, $baselineIds))->whereNull('deleted_at')->exists())->toBeFalse()
                ->and(Translation::query()->withoutGlobalScopes()->whereIn('id', array_diff($newTranslationIds, $baselineIds))->whereNotNull('deleted_at')->exists())->toBeTrue()
                ->and(PageUrl::query()->withoutGlobalScopes()->whereIn('id', $baselineUrls)->pluck('pageable_id')->unique()->all())->toBe([$baselinePage->id])
                ->and(PublishingRevision::query()->where('version_id', $rollback->id)->where('event_type', PublishingRevisionEventEnum::Restored->value)->exists())->toBeTrue()
                ->and(PublishingRevision::query()->where('version_id', $rollback->id)
                    ->where('revisionable_type', SiteDomain::class)
                    ->where('revisionable_id', $siteDomain->id)
                    ->where('revisionable_uuid', (string) $siteDomain->id)->exists())->toBeTrue()
                ->and($site->refresh()->getAttributes())->toBe($siteBefore)
                ->and($languages->map(static fn (Language $language): array => $language->refresh()->getAttributes())->all())->toBe($languagesBefore)
                ->and($unrelated->refresh()->getAttributes())->toBe($unrelatedBefore)
                ->and($unrelated->refresh()->translations()->get()->map->getAttributes()->all())->toBe($unrelatedTranslations);

            $afterRollback = multilingualRollbackDatabaseSnapshot();
            expect(fn (): Version => RollbackPublishingReleaseAction::run($revision, $reviewer))
                ->toThrow(LogicException::class);
            expect(multilingualRollbackDatabaseSnapshot())->toBe($afterRollback);

            $redraftedVersion = publishMultilingualRollbackEdition($baselinePage, $author, $reviewer, [$english->id, $french->id], 'Redrafted copy');
            expectPublishedWorkspaceShadowClaimsReleased($redraftedVersion);
            $redraftedPage = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
            expect($redraftedPage->translations()->get()->pluck('content')->all())->toBe(['Redrafted copy', 'Redrafted copy']);

            RollbackPublishingReleaseAction::run($revision->refresh(), $reviewer, 'Recover baseline after redrafting');
            expect(Version::liveId())->toBe($target->id)
                ->and($baselinePage->refresh()->translations()->get()->pluck('content')->all())->toBe(['Baseline copy', 'Baseline copy']);
        }
    } finally {
        $armed = false;
    }

    expect(WorkspaceRegistry::modelClasses())->toBe($registered)
        ->and(Version::query()->whereIn('id', [$target->id, $second->id])->pluck('manifest', 'id')->all())->toBe($publishedManifests);
})->with([
    'both languages covered' => [true, false],
    'French inherited' => [false, false],
    'covered late failure' => [true, true],
    'inherited late failure' => [false, true],
]);

it('drafts a registered SiteDomain through the real default clone without requiring UUID identity', function (): void {
    $this->freezeTime();
    $registered = WorkspaceRegistry::modelClasses();
    expect($registered)->toContain(SiteDomain::class)->and(count($registered))->toBeGreaterThan(3);
    $author = $this->createUser();
    $site = Site::factory()->withTranslations()->create();
    $domain = $site->siteDomains()->firstOrFail();
    $before = $domain->refresh()->getAttributes();
    expect($domain->hasAttribute('uuid'))->toBeFalse();

    $saved = SaveRecordDraftAction::run($domain, ['path' => 'reviewed-domain-path'], $author);
    $draft = publishingStudioTestInstance($saved->record, SiteDomain::class);
    expect($draft->getKey())->not->toBe($domain->getKey())
        ->and($draft->getAttribute('workspace_id'))->toBe($saved->workspace->id)
        ->and($draft->path)->toBe('/reviewed-domain-path')
        ->and($draft->hasAttribute('uuid'))->toBeFalse()
        ->and($domain->refresh()->getAttributes())->toBe(array_replace($before, [
            'shadowed_by_workspace_id' => $saved->workspace->id,
        ]))
        ->and(SiteDomain::query()->withoutGlobalScopes()->where('workspace_id', $saved->workspace->id)->count())->toBe(1)
        ->and(WorkspaceRegistry::modelClasses())->toBe($registered);
});
