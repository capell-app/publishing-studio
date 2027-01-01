<?php

declare(strict_types=1);

use Capell\Admin\Support\Notifications\FailureReason;
use Capell\PublishingStudio\Checks\PublishCheckResult;
use Capell\PublishingStudio\Checks\PublishCheckSeverity;
use Capell\PublishingStudio\Exceptions\EmbargoActiveException;
use Capell\PublishingStudio\Exceptions\PublishBlockedByChecksException;
use Capell\PublishingStudio\Exceptions\ReleaseWindowClosedException;
use Capell\PublishingStudio\Exceptions\StaleWorkspaceException;
use Capell\PublishingStudio\Exceptions\UrlCollisionException;
use Capell\PublishingStudio\Models\Workspace;
use Carbon\CarbonImmutable;

it('gives an expected refusal its own reason, without a record number or a fault reference', function (Closure $refusal, string $says): void {
    $workspace = new Workspace;
    $workspace->forceFill(['id' => 47110, 'name' => 'Spring']);

    $reason = FailureReason::of($refusal($workspace));

    expect($reason->reference)->toBeNull()
        ->and($reason->sentence)->toContain($says)
        ->not->toMatch('/47110|81230|94560/')
        ->not->toContain('capell-publishing-studio::');
})->with([
    'an address in the way' => [fn (Workspace $workspace): Throwable => new UrlCollisionException($workspace, [['site_id' => 81230, 'language_id' => 94560, 'url' => '/offers']]), '/offers'],
    'a newer version' => [fn (Workspace $workspace): Throwable => new StaleWorkspaceException($workspace, 81230), 'Spring'],
    'a date in the future' => [fn (Workspace $workspace): Throwable => new EmbargoActiveException($workspace, CarbonImmutable::parse('2031-03-04 09:00')), '2031'],
    'a closed release window' => [fn (Workspace $workspace): Throwable => new ReleaseWindowClosedException($workspace, CarbonImmutable::parse('2032-03-04 09:00')), '2032'],
    'a check that found something' => [fn (): Throwable => new PublishBlockedByChecksException([new PublishCheckResult('seo', 'SEO', PublishCheckSeverity::Error, ['Missing title.'])]), 'Missing title.'],
]);
