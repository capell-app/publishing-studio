<?php

declare(strict_types=1);

use Capell\PublishingStudio\Models\Workspace;

it('matches only workspaces the user has signed off in the current round', function (): void {
    $user = $this->createUser();
    $other = $this->createUser();
    $signed = Workspace::factory()->inReview()->create();
    $this->signOff($signed, $user);
    $signedByOther = Workspace::factory()->inReview()->create();
    $this->signOff($signedByOther, $other);
    $untouched = Workspace::factory()->inReview()->create();

    expect(Workspace::query()->approvedInCurrentRoundBy($user)->pluck('id')->all())->toBe([$signed->id])
        ->and(Workspace::query()->whereKey($untouched->id)->approvedInCurrentRoundBy($user)->exists())->toBeFalse();
});

it('stops matching once the workspace is resubmitted for a new round', function (): void {
    $user = $this->createUser();
    $workspace = Workspace::factory()->inReview()->create();
    $this->signOff($workspace, $user);
    $workspace->submitForApproval($this->createUser());

    expect(Workspace::query()->approvedInCurrentRoundBy($user)->exists())->toBeFalse();
});
