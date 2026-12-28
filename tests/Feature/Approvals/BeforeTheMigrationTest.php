<?php

declare(strict_types=1);

use Capell\Admin\Actions\PersistMissingSettingsDefaultsAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\PublishingStudio\Actions\Review\InstallPageReviewRolesAction;
use Capell\PublishingStudio\Filament\Settings\PublishingStudioSettingsSchema;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Filament\Facades\Filament;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema as FormSchema;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Livewire\Livewire;
use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Spatie\LaravelSettings\Migrations\SettingsMigrator;
use Spatie\Permission\PermissionRegistrar;

/** The new code runs on a site before its migrations do: at every deploy, and for longer when one of them fails. */
uses(CreatesAdminUser::class, UsesIsolatedMigrationDatabase::class);

beforeEach(function (): void {
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    auth()->logout();
    new ReflectionProperty(WorkspaceSchema::class, 'tableExists')->setValue(null, []);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function withoutApprovalsRow(): void
{
    resolve(SettingsMigrator::class)->deleteIfExists('publishing_studio.approvals');
    app()->forgetInstance(PublishingStudioSettings::class);
}

function approvalsMigration(): void
{
    $migration = require dirname(__DIR__, 3) . '/database/settings/2026_12_26_120000_add_publishing_studio_approvals_setting.php';
    assert($migration instanceof SettingsMigration);
    $migration->up();
    app()->forgetInstance(PublishingStudioSettings::class);
}

it('goes on as before the update while the row for approvals is missing', function (?bool $oldSwitch): void {
    $sites = Site::factory()->count(2)->create()->modelKeys();

    if ($oldSwitch === null) {
        resolve(SettingsMigrator::class)->delete('publishing_studio.workspaces_enabled');
    } else {
        $this->setWorkspacesEnabled($oldSwitch);
    }

    withoutApprovalsRow();
    $isOn = $oldSwitch !== false;

    expect(PublishingStudioSettings::workspacesEnabled())->toBe($isOn)
        ->and(PublishingStudioSettings::approvalsOn($sites[0]))->toBe($isOn)
        ->and(PublishingStudioSettings::sitesWithApprovals())->toEqualCanonicalizing($isOn ? $sites : []);
})->with(['on' => [true], 'off' => [false], 'no row either' => [null]]);

it('shows the switches as they work now, and a screen that stored nothing yet does not switch approvals off', function (): void {
    $site = Site::factory()->createOne();
    withoutApprovalsRow();
    $livewire = Livewire::test(new class extends Component implements HasSchemas
    {
        use InteractsWithSchemas;

        /** @var array<string, mixed> */
        public array $data = [];

        public function mount(): void
        {
            $this->getSchema('form')?->fill(resolve(PublishingStudioSettings::class)->toArray());
        }

        public function form(FormSchema $schema): FormSchema
        {
            /** @var array<Toggle> $switches */
            $switches = PublishingStudioSettingsSchema::make($schema);

            return $schema->components($switches)->statePath('data');
        }

        public function render(): string
        {
            return '<div></div>';
        }
    });
    expect($livewire->get('data.approvals.' . $site->id))->toBeTrue();

    // Saving any settings screen stores the defaults of rows that are missing.
    PersistMissingSettingsDefaultsAction::run(PublishingStudioSettings::class);
    app()->forgetInstance(PublishingStudioSettings::class);
    expect(PublishingStudioSettings::approvalsOn($site->id))->toBeTrue();

    approvalsMigration();
    $this->setWorkspacesEnabled(false);
    expect(PublishingStudioSettings::approvalsOn($site->id))->toBeTrue();
});

it('leaves what somebody chose alone when the migration runs', function (): void {
    $site = Site::factory()->createOne();
    $this->setApprovals($site, false);
    approvalsMigration();

    expect(PublishingStudioSettings::approvalsOn($site->id))->toBeFalse();
});

it('opens the form and the list, and keeps what an author sends, while neither the row nor the table is there', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->withTranslations($language)->language($language)->create();
    $page = Page::factory()->site($site)->withTranslations($language)->create(['name' => 'Opening hours', 'visible_from' => now()->subDay(), 'visible_until' => null]);
    InstallPageReviewRolesAction::run();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    /** @var User $author */
    $author = test()->createUser();
    $author->assignRoleForSite($site, InstallPageReviewRolesAction::ROLE_CONTRIBUTOR);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    test()->actingAs($author);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    withoutApprovalsRow();
    Schema::drop(TableName::resolve('publishing_approval_requests'));
    new ReflectionProperty(WorkspaceSchema::class, 'tableExists')->setValue(null, []);

    Livewire::test(ListPages::class)->assertOk();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('sendForReview')
        ->fillForm(['name' => 'Winter hours'])
        ->callAction('sendForReview')
        ->assertNotified(__('capell-publishing-studio::approvals.not_ready'));

    expect(PageDraft::of($page)?->part('form')['name'] ?? null)->toBe('Winter hours')
        ->and($page->refresh()->name)->toBe('Opening hours');
});
