<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Core\Contracts\Publishing\PageApprovals;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Capell\PublishingStudio\Actions\Approvals\SendForReviewAction;
use Capell\PublishingStudio\Settings\PublishingStudioSettings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\Livewire;
use Override;

/**
 * Tells the editors of a page whether it is sent for review, and takes what they send. Whoever may write it but not
 * publish it always sends it; the site's "Changes need approval" decides for everybody else.
 */
final class SiteApprovals implements PageApprovals
{
    #[Override]
    public function areOnFor(Model $record): bool
    {
        $siteId = $record->getAttributes()['site_id'] ?? null;

        if (! is_numeric($siteId) || ! ReviewableRecords::includes($record)) {
            return false;
        }

        $person = Auth::user();

        return PublishingStudioSettings::approvalsOn((int) $siteId)
            || ($person instanceof Authenticatable && ! PageReviewGuard::mayPublish($person, $record));
    }

    #[Override]
    public function sendForReview(Model $record, Authenticatable $sender): void
    {
        SendForReviewAction::run($record, $sender);

        // The box that says what waits is not above the form yet. The form looks again and puts it there.
        $form = Livewire::current();

        if ($form instanceof Component) {
            $form->dispatch('refresh-alerts');
        }
    }
}
