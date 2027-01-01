<?php

declare(strict_types=1);

use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\PublishingStudio\Actions\SaveRecordDraftAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\PublishingStudio\Models\Version;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rollback;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\Support\ApprovalHistory;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    config()->set('capell.publishing-studio.publish_checks', []);
});

/** @param array<string, mixed> $values */
function requestAbout(Page $page, array $values = []): ApprovalRequest
{
    return ApprovalRequest::query()->create([
        'site_id' => $page->site_id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->id,
        'requested_by' => User::factory()->create()->id, 'requested_at' => now(), ...$values,
    ]);
}

/** Publishes a copy of the page from a workspace, which takes the place of the page itself. */
function publishCopyOf(Page $page, ?DateTimeInterface $visibleFrom = null): Page
{
    $workspace = SaveRecordDraftAction::run($page, ['name' => 'From the workspace'], User::factory()->create())->workspace;

    if ($visibleFrom instanceof DateTimeInterface) {
        Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', $workspace->id)->update(['visible_from' => $visibleFrom]);
    }

    $workspace->update(['status' => WorkspaceStatusEnum::Approved]);
    resolve(Publisher::class)->publish($workspace->refresh(), bypassWindow: true, bypassChecks: true);

    return Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->sole();
}

it('goes with the page, and its draft, to the copy that takes its place', function (bool $isLive): void {
    $page = Page::factory()->withTranslations()->create(['visible_from' => $isLive ? now()->subDay() : now()->addYears(100), 'visible_until' => null]);
    $draft = $isLive ? PageDraft::query()->create([
        'site_id' => $page->site_id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->id,
        'revision' => 1, 'parts' => ['form' => ['name' => 'Winter hours']], 'saved_at' => now(),
    ]) : null;
    $request = requestAbout($page, ['page_draft_id' => $draft?->id]);
    $live = publishCopyOf($page);

    expect($live->id)->not->toBe($page->id)
        ->and($request->refresh()->record_id)->toBe($live->id)
        ->and($request->isOpenFor($live))->toBeTrue()
        ->and($draft?->refresh()->record_id)->toBe($isLive ? $live->id : null);
})->with(['a live page with a draft' => [true], 'a page nobody sees yet' => [false]]);

it('keeps the approvals of a page in the history of the copy that takes its place', function (): void {
    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->addYears(100), 'visible_until' => null]);
    PublishingStudioSettings::fake(['workspaces_enabled' => true, 'approvals' => [$page->site_id => true]], false);
    ApprovalHistory::sent($page, User::factory()->createOne(['name' => 'Ada Author']));
    $live = publishCopyOf($page);
    $this->actingAsAdmin();

    expect($live->id)->not->toBe($page->id)
        ->and(implode(' ', array_column(ApprovalHistory::of($live), 'text')))->toContain('Ada Author');
});

it('ends when the copy that takes the place is one visitors see', function (int $minutes): void {
    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->addYears(100), 'visible_until' => null]);
    $request = requestAbout($page);
    publishCopyOf($page, now()->addMinutes($minutes));

    expect($request->fresh())->toBeNull();
})->with(['now' => [-5], 'at a date' => [60]]);

it('ends when going back to an earlier release shows the page again', function (): void {
    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->subDay(), 'visible_until' => null]);
    publishCopyOf($page);
    $first = Version::currentLive();
    assert($first instanceof Version);
    $hidden = publishCopyOf(Page::query()->where('uuid', $page->uuid)->sole(), now()->addYears(100));
    $request = requestAbout($hidden);

    new Rollback()->rollbackTo($first->refresh());

    expect($request->fresh())->toBeNull();
});

it('does not come back when a page that went live from its own history is taken off again', function (): void {
    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->subDay(), 'visible_until' => null])->refresh();
    $history = $page->eventSourcedSerializer();
    $whenLive = $history->capture($page);
    $page->update(['visible_from' => now()->addYears(100)]);
    $request = requestAbout($page);

    $history->restore($page, $whenLive);
    $page->refresh();
    expect($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and($request->isOpenFor($page))->toBeFalse();

    $page->update(['visible_until' => now()->subMinute()]);
    expect($request->isOpenFor($page->refresh()))->toBeTrue()
        ->and($request->fresh())->toBeNull();
});

it('is not copied with the page', function (): void {
    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->addYears(100)]);
    requestAbout($page);
    $copy = $page->replicate();
    $copy->fill(['name' => 'Copy'])->save();

    expect(ApprovalRequest::of($copy))->toBeNull()->and(ApprovalRequest::of($page))->not->toBeNull();
});

it('waits in the bin with its page, and goes when the page is deleted for good', function (): void {
    $page = Page::factory()->withTranslations()->create(['visible_from' => now()->addYears(100)]);
    $request = requestAbout($page);
    $other = requestAbout(Page::factory()->withTranslations()->create(['visible_from' => now()->addYears(100)]));

    $page->delete();
    expect($request->fresh())->not->toBeNull();
    $page->restore();
    expect(ApprovalRequest::of($page->refresh())?->isOpenFor($page))->toBeTrue();

    $page->forceDelete();
    expect($request->fresh())->toBeNull()->and($other->fresh())->not->toBeNull();
});
