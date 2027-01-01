<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Contracts\Dashboard\DraftsSentForReview;
use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Actions\Approvals\DescribeWaitingChangesAction;
use Capell\PublishingStudio\Actions\Approvals\SendBackAction;
use Capell\PublishingStudio\Actions\Review\InstallPageReviewRolesAction;
use Capell\PublishingStudio\Actions\Review\ListRecordsSentForReviewAction;
use Capell\PublishingStudio\Livewire\ApprovalNotice;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Sinnbeck\DomAssertions\Support\DomParser;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    // Approvals do not need workspaces.
    $this->setWorkspacesEnabled(false);
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function sendForReviewSite(): Site
{
    $language = Language::factory()->create();

    return Site::factory()->withTranslations($language)->language($language)->create();
}

/** @param array<string, mixed> $attributes */
function sendForReviewPage(Site $site, array $attributes = []): Page
{
    return Page::factory()->site($site)->withTranslations($site->language)->create([
        'name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null, ...$attributes,
    ]);
}

function sendForReviewPerson(Site $site, string $role): User
{
    InstallPageReviewRolesAction::run();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    /** @var User $user */
    $user = test()->createUser();
    $user->assignRoleForSite($site, $role);

    return $user;
}

function sendForReviewActAs(User $user, Site $site): User
{
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $user;
}

/** @param array<string, mixed> $form */
function sendForReviewDraft(Page $page, User $author, array $form = ['name' => 'Winter hours']): PageDraft
{
    return PageDraft::query()->create([
        'site_id' => $page->site_id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->id,
        'started_by' => $author->getKey(), 'saved_by' => $author->getKey(), 'revision' => 1, 'parts' => ['form' => $form], 'saved_at' => now(),
    ]);
}

it('asks everybody who may publish on that site, but not whoever sends it, once', function (): void {
    $site = sendForReviewSite();
    $other = sendForReviewSite();
    $this->setApprovals($site, true);
    $page = sendForReviewPage($site);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $colleague = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publishers = [sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER), sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER)];
    $elsewhere = sendForReviewPerson($other, InstallPageReviewRolesAction::ROLE_REVIEWER);
    sendForReviewActAs($author, $site);
    $draft = sendForReviewDraft($page, $author);

    resolve(PageApprovals::class)->sendForReview($page, $author);
    resolve(PageApprovals::class)->sendForReview($page, $author);

    expect(ApprovalRequest::query()->sole()->only(['page_draft_id', 'requested_by', 'site_id']))
        ->toEqual(['page_draft_id' => $draft->id, 'requested_by' => $author->getKey(), 'site_id' => $site->id])
        ->and(array_map(static fn (User $user): int => $user->notifications()->count(), $publishers))->toBe([1, 1])
        ->and($author->notifications()->count() + $colleague->notifications()->count() + $elsewhere->notifications()->count())->toBe(0)
        ->and(Workspace::query()->count())->toBe(0)
        ->and($page->refresh()->name)->toBe('Opening hours');
});

it('takes nothing for review where the switch is off for whoever may publish, or from somebody who may not edit the page', function (string $case): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, $case !== 'switched off');
    $this->setApprovals(sendForReviewSite(), true);
    $page = sendForReviewPage($site);
    $author = sendForReviewPerson($case === 'another site' ? sendForReviewSite() : $site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    if ($case === 'switched off') {
        $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    }

    sendForReviewActAs($author, $site);

    expect(fn () => resolve(PageApprovals::class)->sendForReview($page, $author))->toThrow(AuthorizationException::class)
        ->and(ApprovalRequest::query()->count())->toBe(0);
})->with(['switched off', 'another site']);

it('lets whoever may write but not publish send for review while approvals are off', function (int $daysAgo): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, false);
    $page = sendForReviewPage($site, ['visible_from' => $daysAgo > 0 ? now()->subDays($daysAgo) : now()->addYears(100)]);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);

    sendForReviewActAs($publisher, $site);
    expect(resolve(PageApprovals::class)->areOnFor($page))->toBeFalse();

    sendForReviewActAs($author, $site);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertActionVisible('sendForReview')->callAction('sendForReview');

    expect(ApprovalRequest::query()->count())->toBe(1)
        ->and($publisher->notifications()->count())->toBe(1)
        ->and(ListRecordsSentForReviewAction::run($publisher, $site->id))->toHaveCount(1)
        ->and(ListRecordsSentForReviewAction::run($author, $site->id))->toBe([]);
})->with(['never published' => 0, 'live' => 1]);

it('says plainly that nobody on the site may publish', function (): void {
    $site = sendForReviewSite();
    $page = sendForReviewPage($site, ['visible_from' => now()->addYears(100)]);
    sendForReviewPerson(sendForReviewSite(), InstallPageReviewRolesAction::ROLE_REVIEWER);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    sendForReviewActAs($author, $site);

    resolve(PageApprovals::class)->sendForReview($page, $author);

    Notification::assertNotified(Notification::make('sent-for-review')->success()
        ->title(__('capell-publishing-studio::approvals.sent'))
        ->body(__('capell-publishing-studio::approvals.nobody_may_publish')));
});

it('tells only whoever sent it that their work was published', function (string $how): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    $isDraft = str_starts_with($how, 'draft');
    $page = sendForReviewPage($site, $isDraft ? [] : ['visible_from' => now()->addYears(100)]);
    $sender = $how === 'own work' ? $publisher : $author;
    sendForReviewActAs($sender, $site);
    if ($isDraft) {
        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Winter hours')->callAction('sendForReview');
    } else {
        resolve(PageApprovals::class)->sendForReview($page, $sender);
    }

    $draft = $isDraft ? PageDraft::query()->sole() : null;
    $before = $author->notifications()->count() + $publisher->notifications()->count();

    ContentLock::query()->delete();
    sendForReviewActAs($publisher, $site);

    if ($how === 'draft planned') {
        $draft?->update(['goes_live_at' => now()->addHour()]);
        expect($author->notifications()->count())->toBe(0);
    }

    $draft instanceof PageDraft ? PublishPageDraftAction::run($page, $publisher, $draft->refresh()->revision) : $page->update(['visible_from' => now()->subMinute()]);
    $page->update(['visible_from' => now()->subMinutes(2)]);

    expect($author->notifications()->count() + $publisher->notifications()->count() - $before)->toBe($how === 'own work' ? 0 : 1);

    if ($how !== 'own work') {
        expect($author->notifications()->sole()->data['title'])->toBe(__('capell-publishing-studio::approvals.published_title', ['page' => $isDraft ? 'Winter hours' : 'Opening hours']));
    }
})->with(['page', 'draft', 'draft planned', 'own work']);

it('tells the sender in their own language, also of a date to come, and not once they left the site', function (int $minutes, bool $hasLeft, ?string $start): void {
    $german = Language::factory()->create(['code' => 'de', 'locale' => 'de_DE']);
    $site = sendForReviewSite();
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $author->forceFill(['preferred_admin_language_id' => $german->id])->save();
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    $page = sendForReviewPage($site, ['visible_from' => now()->addYears(100)]);
    sendForReviewActAs($author, $site);
    resolve(PageApprovals::class)->sendForReview($page, $author);

    if ($hasLeft) {
        $author->removeRoleForSite($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    }

    sendForReviewActAs($publisher, $site);
    $page->update(['visible_from' => now()->addMinutes($minutes)]);

    $titles = $author->notifications()->get()->map(static fn (object $notice): string => $notice->data['title'])->all();
    expect($titles)->toHaveCount($start === null ? 0 : 1);

    if ($start !== null && $start !== '') {
        expect($titles[0])->toStartWith($start);
    }
})->with([
    'published' => [-1, false, '„Opening hours“ wurde veröffentlicht'],
    'planned' => [1440, false, '„Opening hours“ geht online: '],
    'left the site' => [-1, true, null],
]);

it('says that a page waits for review in the lists until it is decided', function (): void {
    $site = sendForReviewSite();
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    $page = sendForReviewPage($site, ['visible_from' => now()->addYears(100)]);
    $status = static function () use ($page): string {
        app()->forgetScopedInstances();

        return resolve(PageTableStatusResolver::class)->resolve($page->refresh())->shortLabel;
    };
    sendForReviewActAs($author, $site);
    expect($status())->toBe('Draft');

    resolve(PageApprovals::class)->sendForReview($page, $author);
    expect($status())->toBe('Waiting for review')
        ->and(resolve(DraftsSentForReview::class)->waitingAmong([$page]))->toBe([$page->id]);
    Livewire::test(ListPages::class)->assertSee('Waiting for review');

    sendForReviewActAs($publisher, $site);
    SendBackAction::run($page, $publisher, 'Say which days.');
    expect($status())->toBe('Draft')
        ->and(resolve(DraftsSentForReview::class)->waitingAmong([$page]))->toBe([]);
});

it('sends a page back with a note the author sees, and takes it again after that', function (): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $page = sendForReviewPage($site);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    sendForReviewActAs($author, $site);
    $draft = sendForReviewDraft($page, $author);
    resolve(PageApprovals::class)->sendForReview($page, $author);

    sendForReviewActAs($publisher, $site);
    expect(ApprovalNotice::showsForRecord($page))->toBeTrue();
    Livewire::test(ApprovalNotice::class, ['record' => $page])
        ->assertSee('Opening hours')->assertSee('Winter hours')
        ->assertActionVisible('sendBack')
        ->callAction('sendBack', ['note' => '']);
    expect(ApprovalRequest::query()->sole()->wasSentBack())->toBeFalse();
    Livewire::test(ApprovalNotice::class, ['record' => $page])
        ->callAction('sendBack', ['note' => 'Say which days.']);

    expect(SendBackAction::run($page, $publisher, 'Twice'))->toBeFalse()
        ->and($draft->fresh())->not->toBeNull()
        ->and($author->notifications()->sole()->data['body'])->toContain('Say which days.');

    sendForReviewActAs($author, $site);
    Livewire::test(ApprovalNotice::class, ['record' => $page])->assertSee('Say which days.')->assertActionHidden('sendBack');
    resolve(PageApprovals::class)->sendForReview($page, $author);

    expect(ApprovalRequest::query()->sole()->only(['sent_back_at', 'note', 'sent_back_by']))->toBe(['sent_back_at' => null, 'note' => null, 'sent_back_by' => null])
        ->and($publisher->notifications()->count())->toBe(2);
});

it('shows a page name, a person and a note in a notice as they were typed', function (): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $page = sendForReviewPage($site, ['name' => 'Prices <b>2027</b>']);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $author->forceFill(['name' => 'Ada <b>Byron</b>'])->save();
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    sendForReviewActAs($author, $site);
    sendForReviewDraft($page, $author);
    resolve(PageApprovals::class)->sendForReview($page, $author);

    sendForReviewActAs($publisher, $site);
    SendBackAction::run($page, $publisher, 'Add the <b>dates</b>');

    $waiting = $publisher->notifications()->sole()->data;
    $back = $author->notifications()->sole()->data;

    expect($waiting['title'] . $waiting['body'] . $back['title'] . $back['body'])
        ->not->toContain('<b>')
        ->toContain(e('Prices <b>2027</b>'), e('Ada <b>Byron</b>'), e('Add the <b>dates</b>'));
});

it('lets nobody decide who may not publish it, or who sent it', function (string $who): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $page = sendForReviewPage($site, ['visible_from' => now()->addYears(100)]);
    $sender = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    sendForReviewActAs($sender, $site);
    resolve(PageApprovals::class)->sendForReview($page, $sender);
    $person = match ($who) {
        'the sender' => $sender,
        'a writer' => sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR),
        default => sendForReviewPerson(sendForReviewSite(), InstallPageReviewRolesAction::ROLE_REVIEWER),
    };
    sendForReviewActAs($person, $site);

    Livewire::test(ApprovalNotice::class, ['record' => $page])->assertActionHidden('sendBack');
    expect(fn () => SendBackAction::run($page, $person, 'No'))->toThrow(AuthorizationException::class)
        ->and(ApprovalRequest::query()->sole()->wasSentBack())->toBeFalse();
})->with(['the sender', 'a writer', 'a publisher of another site']);

it('waits no more once the draft is published or discarded, or the page is live', function (string $ending): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    $page = sendForReviewPage($site, $ending === 'draft gone' ? [] : ['visible_from' => now()->addYears(100)]);
    sendForReviewActAs($author, $site);
    $draft = $ending === 'draft gone' ? sendForReviewDraft($page, $author) : null;
    resolve(PageApprovals::class)->sendForReview($page, $author);

    sendForReviewActAs($publisher, $site);
    expect(ListRecordsSentForReviewAction::run($publisher, $site->id))->toHaveCount(1)
        ->and(ApprovalNotice::showsForRecord($page))->toBeTrue();

    $draft instanceof PageDraft ? $draft->delete() : $page->update(['visible_from' => now()->subMinute()]);

    expect(ApprovalNotice::showsForRecord($page->refresh()))->toBeFalse()
        ->and(ListRecordsSentForReviewAction::run($publisher, $site->id))->toBe([])
        ->and(SendBackAction::run($page, $publisher, 'Too late'))->toBeFalse();
})->with(['draft gone', 'page live']);

it('ends a request once the page is published or gets a date, so it does not come back when the page is taken off', function (int $minutes): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    $page = sendForReviewPage($site, ['visible_from' => now()->addYears(100)]);
    sendForReviewActAs($author, $site);
    resolve(PageApprovals::class)->sendForReview($page, $author);

    sendForReviewActAs($publisher, $site);
    $page->update(['visible_from' => now()->addMinutes($minutes)]);
    $page->update(['visible_from' => now()->addYears(100)]);

    expect(ApprovalNotice::showsForRecord($page->refresh()))->toBeFalse()
        ->and(ListRecordsSentForReviewAction::run($publisher, $site->id))->toBe([]);

    sendForReviewActAs($author, $site);
    resolve(PageApprovals::class)->sendForReview($page, $author);

    expect($publisher->notifications()->count())->toBe(2);
})->with(['published' => -1, 'scheduled' => 60]);

it('asks only somebody who may decide to publish it or send it back', function (): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $colleague = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    $page = sendForReviewPage($site);
    sendForReviewActAs($author, $site);
    sendForReviewDraft($page, $author);
    resolve(PageApprovals::class)->sendForReview($page, $author);

    sendForReviewActAs($colleague, $site);
    Livewire::test(ApprovalNotice::class, ['record' => $page])->assertSee('sent this for review')->assertDontSee('Publish it or send it back');
    sendForReviewActAs($publisher, $site);
    Livewire::test(ApprovalNotice::class, ['record' => $page])->assertSee('Publish it or send it back')->assertSee('Before:');
});

it('says when a draft changes more than words', function (): void {
    $page = sendForReviewPage(sendForReviewSite())->refresh();
    $words = $page->translations()->sole();
    $author = User::factory()->createOne();
    $names = static function (array $form) use ($page, $author): array {
        PageDraft::query()->delete();

        return array_column(DescribeWaitingChangesAction::run($page, sendForReviewDraft($page, $author, ['name' => 'Winter hours', ...$form])), 'name');
    };
    $same = [
        'parent_id' => $page->parent_id,
        'layout_id' => $page->layout_id,
        'visible_from' => now()->toDateTimeString(),
        'translations' => ['record-' . $words->id => ['id' => $words->id, 'title' => $words->title]],
    ];
    $more = resolve(PageFormDraftPart::class)->name();

    expect($names($same))->toBe(['Name'])
        ->and($names([...$same, 'meta' => ['show_hero' => true]]))->toBe(['Name'])
        ->and($names([...$same, 'meta' => ['show_hero' => false]]))->toBe(['Name', $more])
        ->and($names(array_replace($same, ['layout_id' => (int) $page->layout_id + 1])))->toBe(['Name', $more])
        ->and($names(array_replace($same, ['translations' => [...$same['translations'], 'new' => ['title' => 'Öffnungszeiten']]])))->toBe(['Name', $more]);
});

it('names nothing but the title when only that was changed in the page form', function (): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $page = sendForReviewPage($site);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    sendForReviewActAs($author, $site);
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $words = array_key_first($form->get('data.translations'));
    $form->set('data.translations.' . $words . '.title', 'Winter hours')->callAction('sendForReview');

    expect(array_column(DescribeWaitingChangesAction::run($page->refresh(), PageDraft::query()->sole()), 'name'))->toBe(['Title']);
});

it('names the big heading when a draft changes only its formatting', function (?string $live, ?string $typed, bool $isNamed): void {
    $page = sendForReviewPage(sendForReviewSite());
    $words = $page->translations()->sole();
    $words->update(['title' => 'Opening hours', 'meta' => array_filter([...(array) $words->meta, 'title_html' => $live])]);

    $draft = sendForReviewDraft($page, User::factory()->createOne(), [
        'name' => 'Winter hours',
        'translations' => ['record-' . $words->id => ['id' => $words->id, 'title' => 'Opening hours', 'meta' => ['title_html' => $typed]]],
    ]);

    expect(in_array('Formatted heading', array_column(DescribeWaitingChangesAction::run($page->refresh(), $draft), 'name'), true))->toBe($isNamed);
})->with([
    'given' => [null, 'Opening <em>hours</em>', true],
    'changed' => ['Opening <em>hours</em>', '<strong>Opening</strong> hours', true],
    'removed' => ['Opening <em>hours</em>', null, true],
    'the same' => ['Opening <em>hours</em>', 'Opening <em>hours</em>', false],
    'never there' => [null, null, false],
]);

it('keeps a request that waits in view after the switch is turned off', function (): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $page = sendForReviewPage($site);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    sendForReviewActAs($author, $site);
    sendForReviewDraft($page, $author);
    resolve(PageApprovals::class)->sendForReview($page, $author);
    $this->setApprovals($site, false);
    $publisher = sendForReviewActAs(sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER), $site);

    expect(ApprovalNotice::showsForRecord($page))->toBeTrue()
        ->and(SendBackAction::run($page, $publisher, 'Later'))->toBeTrue();
});

it('marks what a draft changes in each language, without markup, and leaves out what stayed the same', function (): void {
    $site = sendForReviewSite();
    $page = sendForReviewPage($site);
    $words = $page->translations()->sole();
    $words->update(['title' => 'Hours', 'content' => '<p>Open on Monday</p>']);

    $draft = sendForReviewDraft($page, User::factory()->createOne(), [
        'name' => 'Opening hours',
        'translations' => ['record-' . $words->id => ['id' => $words->id, 'title' => 'Hours', 'content' => '<p>Open on <strong>Tuesday</strong></p><script>x</script>']],
    ]);

    $changes = DescribeWaitingChangesAction::run($page, $draft);

    expect($changes)->toHaveCount(1)
        ->and($changes[0]->before)->toBe('Open on Monday')
        ->and($changes[0]->after)->toStartWith('Open on Tuesday')
        ->and($changes[0]->after)->not->toContain('<');
});

it('reads the rich text of the form as words, and lists only what changed in it', function (): void {
    $page = sendForReviewPage(sendForReviewSite());
    $words = $page->translations()->sole();
    $tree = static fn (string $text, ?string $link = null): array => ['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'attrs' => ['textAlign' => 'start'], 'content' => $text === '' ? [] : [
            ['type' => 'text', 'text' => $text, 'marks' => $link === null ? [] : [['type' => 'link', 'attrs' => ['href' => $link]]]],
        ]],
    ]];
    $changes = static function (?string $live, array $content) use ($page, $words): array {
        $words->update(['title' => 'Hours', 'content' => $live]);
        PageDraft::query()->delete();

        return DescribeWaitingChangesAction::run($page, sendForReviewDraft($page, User::factory()->createOne(), [
            'translations' => ['record-' . $words->id => ['id' => $words->id, 'title' => 'New hours', 'content' => $content]],
        ]));
    };

    // Nothing written yet: only the title, and no word about types or alignment.
    expect(array_column($changes(null, $tree('')), 'after'))->toBe(['New hours'])
        ->and(array_column($changes('[]', $tree('')), 'after'))->toBe(['New hours'])
        ->and(array_column($changes('<p>Tea &amp; cake</p>', $tree('Tea & cake')), 'after'))->toBe(['New hours']);

    $long = str_repeat('Käse und Brot. ', 60);
    $late = $changes('<p>' . $long . 'Until five.</p>', $tree($long . 'Until six.'));
    expect($late)->toHaveCount(2)
        ->and($late[1]->before)->toStartWith('…')->toEndWith('Until five.')
        ->and($late[1]->after)->toStartWith('…')->toEndWith('Until six.');

    $link = $changes('<p><a class="x" href="/old?a=1&amp;b=2">Menu</a></p>', $tree('Menu', '/new'));
    expect($link)->toHaveCount(2)->and($link[1]->before)->toBeNull()->and($link[1]->after)->toBeNull()
        ->and($changes('<p><a class="x" href="/old?a=1&amp;b=2">Menu</a></p>', $tree('Menu', '/old?a=1&b=2')))->toHaveCount(1);
});

/** @return array{author: string, publisher: string} the page form as each of them sees it */
function sendForReviewForms(Page $page, Site $site, User $author, User $publisher): array
{
    return array_map(static function (User $person) use ($page, $site): string {
        sendForReviewActAs($person, $site);

        return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html();
    }, ['author' => $author, 'publisher' => $publisher]);
}

/** @return list<string> what the buttons do that name this action, each once: a test draws the box above the form twice */
function sendForReviewButtons(string $html, string $action): array
{
    $found = new DOMXPath(DomParser::new($html)->getDocument())->query('//button[contains(@*[name()="wire:click"], "' . $action . '")]');
    assert($found instanceof DOMNodeList);

    return array_values(array_unique(array_map(static fn (DOMNameSpaceNode|DOMNode $button): string => $button instanceof DOMElement ? $button->getAttribute('wire:click') : '', iterator_to_array($found, false))));
}

it('says in one box what waits, with the way to the live page, and Discard only for whoever cannot publish', function (string $state): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    $page = sendForReviewPage($site, $state === 'comes down later' ? ['visible_until' => now()->addMonth()] : []);
    sendForReviewActAs($author, $site);
    sendForReviewDraft($page, $author);

    // Nobody asked yet: the line of the page form says it.
    foreach (sendForReviewForms($page, $site, $author, $publisher) as $form) {
        expect($form)->toContain('data-page-saving-line', __('capell-admin::page_saving.waiting'));
    }

    sendForReviewActAs($author, $site);
    resolve(PageApprovals::class)->sendForReview($page, $author);

    if ($state === 'sent back') {
        SendBackAction::run($page, $publisher, 'Shorter, please.');
    }

    foreach (sendForReviewForms($page, $site, $author, $publisher) as $who => $form) {
        // The date the page comes down is not in the box, so the line keeps that and nothing else.
        expect(str_contains($form, 'data-page-saving-line'))->toBe($state === 'comes down later')
            ->and($form)->not->toContain(__('capell-admin::page_saving.waiting'))
            ->and(sendForReviewButtons($form, 'discardPageDraft'))->toBe($who === 'author' ? ["\$parent.mountAction('discardPageDraft')"] : [])
            ->and(substr_count($form, __('capell-admin::page_saving.see_live')))->toBe(substr_count($form, 'data-approval-notice='));
    }
})->with(['waiting', 'sent back', 'comes down later']);

it('shows the author that it was sent, on the main button, until it comes back', function (): void {
    $site = sendForReviewSite();
    $this->setApprovals($site, true);
    $author = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    $publisher = sendForReviewPerson($site, InstallPageReviewRolesAction::ROLE_REVIEWER);
    $page = sendForReviewPage($site);
    $button = static function () use ($page, $author, $site): ?DOMElement {
        sendForReviewActAs($author, $site);
        $html = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertActionVisible('sendForReview')->html();
        $found = new DOMXPath(DomParser::new($html)->getDocument())->query('//button[contains(@*[name()="wire:click"], "sendForReview")]');
        assert($found instanceof DOMNodeList && $found->length === 1);
        $element = $found->item(0);

        return $element instanceof DOMElement ? $element : null;
    };
    sendForReviewActAs($author, $site);
    sendForReviewDraft($page, $author);

    expect($button()?->hasAttribute('data-sent-for-review'))->toBeFalse()
        ->and(trim((string) $button()?->textContent))->toBe('Send for review');

    resolve(PageApprovals::class)->sendForReview($page, $author);

    // Both words are there: the browser shows the second as soon as something is typed.
    expect($button()?->getAttribute('x-bind:disabled'))->toBe('isSent')
        ->and((string) $button()?->textContent)->toContain('Sent for review', 'Send for review');

    SendBackAction::run($page, $publisher, 'Shorter, please.');

    expect($button()?->hasAttribute('data-sent-for-review'))->toBeFalse();
});

it('leaves an action alone that gets its name later', function (): void {
    expect(Action::make()->name('later')->getName())->toBe('later');
});
