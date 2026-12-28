<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\PublishingStudio\Actions\CopyOnWriteAction;
use Capell\PublishingStudio\Actions\Review\AnchorStagedPageContentAction;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Exceptions\LiveEditConflictException;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\PublishAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Actions\ScheduleAction;
use Capell\PublishingStudio\Filament\Resources\PublishingStudio\Pages\ManagePublishingStudio;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Capell\PublishingStudio\Rebaser;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell.publishing-studio.release_windows.enabled', false);
    Role::findOrCreate('super_admin');
    $admin = $this->createUser();
    $admin->assignRole('super_admin');
    $this->actingAs($admin);
});

/** @return array{page: Page, translation: Translation, workspace: Workspace} */
function pageDraftWithWords(): array
{
    $page = Page::factory()->create(['name' => 'Opening hours']);
    $translation = Translation::factory()->translatable($page)->language(Language::factory()->create())->create(['title' => 'First words']);
    $workspace = Workspace::factory()->approved()->create(['name' => 'Summer hours']);
    $copy = (new CopyOnWriteAction)->cloneForEdit($page->fresh(), $workspace);
    AnchorStagedPageContentAction::run($page->fresh(), $copy, $workspace);
    DB::table($translation->getTable())->where('workspace_id', $workspace->id)->update(['title' => 'Draft words']);

    return ['page' => $page, 'translation' => $translation, 'workspace' => $workspace];
}

/** @return list<mixed> */
function livePageWords(Page $page): array
{
    $liveId = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', 0)->whereNull('deleted_at')->value('id');

    return array_values(DB::table((new Translation)->getTable())
        ->where('translatable_type', $page->getMorphClass())
        ->where('translatable_id', $liveId)
        ->where('workspace_id', 0)
        ->whereNull('deleted_at')
        ->orderBy('title')
        ->pluck('title')
        ->all());
}

function changeLiveTranslation(Translation $translation, string $title): void
{
    Translation::query()->withoutGlobalScopes()->findOrFail($translation->id)->update(['title' => $title]);
}

it('refuses to publish a page over live words changed since its draft was started', function (): void {
    ['page' => $page, 'translation' => $translation, 'workspace' => $workspace] = pageDraftWithWords();
    changeLiveTranslation($translation, 'Live correction');

    expect(fn (): mixed => (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true))
        ->toThrow(LiveEditConflictException::class, 'Page “Opening hours”')
        ->and(livePageWords($page))->toBe(['Live correction']);
});

it('does not stop a page for a language only live has, because publishing keeps it', function (): void {
    ['page' => $page, 'workspace' => $workspace] = pageDraftWithWords();
    $added = Translation::factory()->translatable($page)->language(Language::factory()->create())->create(['title' => 'Neue Worte']);
    changeLiveTranslation($added, 'Neuere Worte');

    (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true);

    expect(livePageWords($page))->toBe(['Draft words', 'Neuere Worte']);
});

it('refuses to publish words approved on their own over live words changed since', function (): void {
    $page = Page::factory()->create(['name' => 'Opening hours']);
    $language = Language::factory()->create(['name' => 'Welsh']);
    $translation = Translation::factory()->translatable($page)->language($language)->create(['title' => 'First words']);
    $workspace = Workspace::factory()->approved()->create();
    (new CopyOnWriteAction)->cloneForEdit($translation->fresh()->fill(['title' => 'Approved words']), $workspace);
    $rebaser = new Rebaser;

    expect($rebaser->analyse($workspace)->hasConflicts())->toBeFalse();

    changeLiveTranslation($translation, 'Live correction');
    $report = $rebaser->analyse($workspace);

    expect($report->conflictCount())->toBe(1)
        ->and(fn (): mixed => (new Publisher)->publish($workspace, bypassWindow: true, bypassChecks: true))
        ->toThrow(LiveEditConflictException::class, 'Page “Opening hours” (Welsh)');

    $rebaser->resolve($workspace, [Translation::class => [$report->conflicts()[Translation::class][0] => 'keep-mine']]);

    expect($rebaser->analyse($workspace)->hasConflicts())->toBeFalse();

    changeLiveTranslation($translation, 'Second correction');
    $rebaser->resolve($workspace, [Translation::class => [$report->conflicts()[Translation::class][0] => 'take-live']]);

    expect(DB::table($translation->getTable())->where('workspace_id', $workspace->id)->exists())->toBeFalse()
        ->and(livePageWords($page))->toBe(['Second correction']);
});

it('names the changed page and publishes only after the person agrees to replace it', function (): void {
    ['page' => $page, 'translation' => $translation, 'workspace' => $workspace] = pageDraftWithWords();
    changeLiveTranslation($translation, 'Live correction');

    $screen = Livewire::test(ManagePublishingStudio::class)
        ->mountAction(TestAction::make(PublishAction::class)->table($workspace))
        ->assertMountedActionModalSee('Page “Opening hours”')
        ->assertMountedActionModalDontSee('No conflicts detected')
        ->callMountedAction()
        ->assertHasActionErrors(['replace_live_changes']);

    expect(livePageWords($page))->toBe(['Live correction']);

    $screen->setActionData(['replace_live_changes' => true])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified(__('capell-admin::workspace.notifications.published'));

    expect(livePageWords($page))->toBe(['Draft words'])
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Published);
});

it('publishes nothing when live changes again after the person was asked', function (): void {
    ['page' => $page, 'translation' => $translation, 'workspace' => $workspace] = pageDraftWithWords();
    changeLiveTranslation($translation, 'Live correction');

    $screen = Livewire::test(ManagePublishingStudio::class)
        ->mountAction(TestAction::make(PublishAction::class)->table($workspace))
        ->setActionData(['replace_live_changes' => true]);

    changeLiveTranslation($translation, 'Second correction');

    $screen->callMountedAction()
        ->assertNotified(__('capell-admin::workspace.notifications.publish_blocked'));

    expect(livePageWords($page))->toBe(['Second correction'])
        ->and($workspace->refresh()->status)->toBe(WorkspaceStatusEnum::Approved);
});

it('says to choose Publish again when live changes after the window opened without a question', function (): void {
    ['page' => $page, 'translation' => $translation, 'workspace' => $workspace] = pageDraftWithWords();

    $screen = Livewire::test(ManagePublishingStudio::class)
        ->mountAction(TestAction::make(PublishAction::class)->table($workspace))
        ->assertMountedActionModalSee(__('capell-admin::workspace.publish.ready'));
    changeLiveTranslation($translation, 'Live correction');

    // The question appears only now, without the live state it asks about, so ticking it agrees to nothing.
    $screen->callMountedAction()
        ->setActionData(['replace_live_changes' => true])
        ->callMountedAction()
        ->assertNotified(
            Notification::make()
                ->title(__('capell-admin::workspace.notifications.publish_blocked'))
                ->body('This was changed on the live site after this draft was started: Page “Opening hours” (text). ' . __('capell-publishing-studio::workspace.live_edit_conflict.reopen'))
                ->danger(),
        );

    expect(livePageWords($page))->toBe(['Live correction']);
});

it('quotes the advice setup wrote before a workspace that still shows it goes live', function (string $action): void {
    // Bug caught: Publish or Schedule in the list of workspaces puts setup's advice in front of visitors without a word.
    ['page' => $page, 'workspace' => $workspace] = pageDraftWithWords();
    $advice = '<p>Give the best way to reach you first, whether that is a phone number or a form.</p>';
    $workspace->runInContext(static fn (): bool => Translation::query()->where('workspace_id', $workspace->id)->sole()->update(['content' => $advice]));
    $site = Site::query()->findOrFail($page->site_id);
    $site->forceFill(['meta' => [...$site->meta ?? [], 'guided_setup' => [
        'page_uuids' => [$page->uuid],
        'spec' => ['pages' => [['slug' => 'contact', 'sections' => [['content' => $advice]]]]],
    ]]])->save();

    Livewire::test(ManagePublishingStudio::class)
        ->mountAction(TestAction::make($action)->table($workspace))
        ->assertMountedActionModalSee('Give the best way to reach you first');
})->with(['Publish' => PublishAction::class, 'Schedule' => ScheduleAction::class]);
