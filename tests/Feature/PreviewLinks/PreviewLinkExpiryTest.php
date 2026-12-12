<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\PublishingStudio\Filament\Resources\PreviewLinks\Pages\ManagePreviewLinks;
use Capell\PublishingStudio\Models\PreviewLink;
use Capell\PublishingStudio\Models\Workspace;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('uses translated empty state copy when no visible preview links exist', function (): void {
    Permission::findOrCreate('View:Workspace');

    $allowedSite = Site::factory()->create();
    $blockedSite = Site::factory()->create();
    $viewer = publishingStudioTestInstance(
        test()->createUserWithPermission('View:Workspace'),
        User::class,
    );
    Role::findOrCreate('publishing-studio-site-viewer');
    $viewer->assignRoleForSite($allowedSite, 'publishing-studio-site-viewer');
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($allowedSite->getKey());
    $viewer->unsetRelation('roles');

    $workspace = Workspace::factory()->create();
    Page::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'site_id' => $blockedSite->getKey(),
    ]);
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->getKey(),
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    test()->actingAs($viewer);

    $component = livewire(ManagePreviewLinks::class)
        ->assertOk()
        ->assertCountTableRecords(0);

    $page = $component->instance();
    throw_unless($page instanceof ManagePreviewLinks, RuntimeException::class, 'Expected the ManagePreviewLinks component.');

    $table = $page->getTable();

    expect($table->getEmptyStateHeading())->toBe('No preview links found')
        ->and($table->getEmptyStateDescription())->toBeNull()
        ->and(PreviewLink::query()->whereKey($link->getKey())->exists())->toBeTrue();
});

it('extend action bumps expires_at by 24 hours', function (): void {
    $workspace = Workspace::factory()->create();
    $originalExpiresAt = CarbonImmutable::now()->addHour();

    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => $originalExpiresAt,
    ]);

    livewire(ManagePreviewLinks::class)
        ->callTableAction('extend', $link)
        ->assertHasNoTableActionErrors();

    $freshLink = publishingStudioTestInstance(PreviewLink::query()->find($link->id), PreviewLink::class);
    $expectedExpiresAt = $originalExpiresAt->addMinutes(1440);

    expect($freshLink->expires_at->timestamp)->toBe($expectedExpiresAt->timestamp);
});

it('extend action leaves the token unchanged', function (): void {
    $workspace = Workspace::factory()->create();
    $originalToken = PreviewLink::generateToken();

    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => $originalToken,
        'issued_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    livewire(ManagePreviewLinks::class)
        ->callTableAction('extend', $link)
        ->assertHasNoTableActionErrors();

    $freshLink = publishingStudioTestInstance(PreviewLink::query()->find($link->id), PreviewLink::class);

    expect($freshLink->token)->toBe($originalToken);
});

it('extend action is disabled for a revoked preview link', function (): void {
    $workspace = Workspace::factory()->create();

    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now()->subHour(),
        'expires_at' => CarbonImmutable::now()->addHour(),
        'revoked_at' => CarbonImmutable::now()->subMinutes(5),
    ]);

    livewire(ManagePreviewLinks::class)
        ->assertTableActionDisabled('extend', $link);
});

it('extend action is enabled for an expired but non-revoked preview link', function (): void {
    $workspace = Workspace::factory()->create();

    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now()->subDays(2),
        'expires_at' => CarbonImmutable::now()->subHour(),
    ]);

    livewire(ManagePreviewLinks::class)
        ->filterTable('hide_expired', false)
        ->assertTableActionEnabled('extend', $link);
});

it('includes a usable renewed URL and its new expiry in the extension success notification', function (): void {
    Route::get('/', fn (): string => 'ok')->name('capell-frontend.index');
    $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00:00'));
    $workspace = Workspace::factory()->create();
    $link = PreviewLink::query()->create([
        'workspace_id' => $workspace->id,
        'token' => PreviewLink::generateToken(),
        'issued_at' => CarbonImmutable::now()->subDays(3),
        'expires_at' => CarbonImmutable::now()->subDays(2),
    ]);

    livewire(ManagePreviewLinks::class)->filterTable('hide_expired', false)->callTableAction('extend', $link)->assertHasNoTableActionErrors();
    resolve(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotificationsFromSession();
    $notification = publishingStudioTestInstance($notifications->notifications->last(), Notification::class);
    $body = $notification->getBody();
    throw_unless(is_string($body), RuntimeException::class, 'Expected renewal handoff notification body.');
    $dom = HTMLDocument::createFromString($body, LIBXML_NOERROR, 'UTF-8');
    $url = $dom->querySelector('a')?->getAttribute('href');
    throw_unless(is_string($url), RuntimeException::class, 'Expected renewed preview URL.');
    $fresh = $link->refresh();

    expect(Request::create($url)->hasValidSignature())->toBeTrue()
        ->and($fresh->expires_at->toIso8601String())->toBe('2026-10-26T10:00:00+00:00')
        ->and($dom->querySelector('time')?->getAttribute('datetime'))->toBe($fresh->expires_at->toIso8601String());
});
