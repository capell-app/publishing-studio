<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Enums\WorkspaceStatusEnum;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\SchedulePublishAction;
use Capell\ScreenshotFixtures\FixtureState;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\User;

final class PreparePublishingWorkflowScreenshotAction
{
    public function handle(string $state): string
    {
        $application = getenv('CAPELL_SCREENSHOT_APP_PATH');
        $actor = auth()->user();
        abort_unless(app()->environment(['local', 'testing'])
            && getenv('CAPELL_SCREENSHOT_FIXTURE') === 'record-state'
            && is_string($application)
            && realpath($application) === realpath(base_path())
                && (realpath(base_path()) === realpath((str_contains(__DIR__, '/vendor/capell-app/') ? dirname(__DIR__, 5) : dirname(__DIR__, 4)) . '/vendor/orchestra/testbench-core/laravel')
                    || str_starts_with((string) realpath(base_path()), (str_contains(__DIR__, '/vendor/capell-app/') ? dirname(__DIR__, 5) : dirname(__DIR__, 4)) . '/tmp/testbench-skeletons/'))
            && $actor instanceof User && SiteScope::isGlobalActor($actor), 403);

        require_once (str_contains(__DIR__, '/vendor/capell-app/') ? dirname(__DIR__, 5) : dirname(__DIR__, 4)) . '/scripts/screenshots/FixtureState.php';
        FixtureState::boot();
        abort_unless(in_array($state, ['dashboard', 'in_review', 'approved', 'scheduled'], true), 404);

        $notifications = config('capell.publishing-studio.notifications.enabled', true);
        config()->set('capell.publishing-studio.notifications.enabled', false);
        try {
            (new Workspace)->getConnection()->transaction(function () use ($actor): void {
                foreach ([WorkspaceStatusEnum::InReview, WorkspaceStatusEnum::Approved, WorkspaceStatusEnum::Scheduled] as $status) {
                    $this->prepare($status, $actor);
                }
            });
        } finally {
            config()->set('capell.publishing-studio.notifications.enabled', $notifications);
        }

        $admin = '/' . trim(AdminPanelEntrypoint::path(), '/');

        return match ($state) {
            'dashboard' => $admin . '/publishing-studio/publishing-workflow',
            'scheduled' => $admin . '/publishing-studio/scheduled-publishing',
            default => $admin . '/publishing-studio/workspaces?tab=' . $state,
        };
    }

    private function preparePublicDescription(Page $page): void
    {
        foreach ($page->translations()->get() as $translation) {
            $translation->meta = [
                ...($translation->meta ?? []),
                'description' => 'Explore the studio programme, upcoming workshops and plans for the next season.',
            ];
            if ($translation->isDirty()) {
                $translation->save();
            }
        }
    }

    private function prepare(WorkspaceStatusEnum $status, User $actor): void
    {
        $slug = 'screenshot-workflow-' . $status->value;
        $workspace = Workspace::query()->where('slug', $slug)->first();
        if ($workspace !== null) {
            abort_unless($workspace->status === $status, 409, 'The screenshot workspace has changed state. Use a fresh disposable application.');
            $page = Page::query()->withoutGlobalScopes()
                ->where('workspace_id', 0)->where('shadowed_by_workspace_id', $workspace->id)
                ->where('site_id', Site::query()->firstOrFail()->getKey())->whereNull('deleted_at')->sole();
            $this->preparePublicDescription($page);

            return;
        }

        $name = match ($status) {
            WorkspaceStatusEnum::InReview => 'Studio programme',
            WorkspaceStatusEnum::Approved => 'Approved editorial programme',
            default => 'Scheduled autumn programme',
        };
        $page = Page::factory()->site(Site::query()->firstOrFail())
            ->withTranslations(data: ['title' => $name])->create(['name' => $name]);
        $this->preparePublicDescription($page);
        $workspace = SaveRecordDraftAction::run($page, ['name' => $name . ' — draft'], $actor)->workspace;
        $workspace->forceFill(['slug' => $slug, 'name' => $name, 'settings' => ['requiredApprovalLevels' => 1]])->save();
        $workspace->submitForApproval($actor, 'Programme copy is ready for editorial review.');

        if ($status !== WorkspaceStatusEnum::InReview) {
            $workspace->approve($actor, 1, 'Copy and links checked; approved for publication.');
        }

        if ($status === WorkspaceStatusEnum::Scheduled) {
            resolve(SchedulePublishAction::class)->schedule($workspace, CarbonImmutable::now()->addWeek(), $actor);
            SetWorkspaceSchedulerMetadataAction::run($workspace, [
                'unpublish_at' => CarbonImmutable::now()->addMonth(),
                'embargo_until' => CarbonImmutable::now()->addDays(5),
                'review_reminder_at' => CarbonImmutable::now()->addDays(4),
            ], $actor);
        }
    }
}
