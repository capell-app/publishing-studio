<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Livewire;

use Capell\Admin\Actions\Pages\ResolvePageSavingAction;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\PublishingStudio\Actions\Approvals\DescribeWaitingChangesAction;
use Capell\PublishingStudio\Filament\Resources\Pages\Actions\SendBackPageAction;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Capell\PublishingStudio\Support\PersonName;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Override;

/**
 * Above the form of a page somebody sent for review: who sent it and what it changes, with Send back beside the page's
 * own Publish for whoever may publish it. After that, the note for the author.
 */
class ApprovalNotice extends Widget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    #[Locked]
    public ?Model $record = null;

    protected static bool $isLazy = false;

    protected string $view = 'capell-publishing-studio::livewire.approval-notice';

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = 'full';

    /** Lets the page editor leave it out when nothing waits. */
    public static function showsForRecord(Model $record): bool
    {
        return ! PageReviewGuard::isStagedCopy($record)
            && Gate::allows('update', $record)
            && ApprovalRequest::of($record)?->isOpenFor($record) === true;
    }

    /** Sent, sent back from the arrow or published while this stands above the form. */
    #[On('page-editor-saved')]
    #[On('refresh-alerts')]
    public function refreshNotice(): void {}

    public function sendBackAction(): Action
    {
        return SendBackPageAction::make()->record($this->record);
    }

    #[Override]
    public function render(): View
    {
        $record = $this->record;
        $request = $record instanceof Model && self::showsForRecord($record) ? ApprovalRequest::of($record) : null;
        $viewer = Auth::user();
        $line = $request instanceof ApprovalRequest && $record instanceof Publishable ? ResolvePageSavingAction::run($record, $viewer)->line : null;
        $person = $request?->wasSentBack() === true ? $request->sentBackBy : $request?->requestedBy;

        $changedBy = $record instanceof Model && $request?->wasSentBack() === false ? $request->changedSinceBy($record, $viewer) : null;

        return view($this->view, [
            'request' => $request,
            // They sent something else than what is here now, so whoever decides hears who changed it.
            'changedBy' => $changedBy instanceof Authenticatable ? PersonName::of($changedBy) : null,
            'isOwn' => $request?->isFrom(Auth::user()) === true,
            'mayDecide' => SendBackPageAction::isFor($record),
            'liveUrl' => $line?->liveUrl,
            // Whoever may publish it sends it back or publishes it.
            'mayDiscard' => $line?->canDiscard === true && $record instanceof Model && $viewer instanceof Authenticatable && ! PageReviewGuard::mayPublish($viewer, $record),
            'name' => $person instanceof Authenticatable ? PersonName::of($person) : (string) __('capell-publishing-studio::approvals.somebody'),
            'changes' => $record instanceof Model && $request?->draft instanceof PageDraft && ! $request->wasSentBack()
                ? DescribeWaitingChangesAction::run($record, $request->draft)
                : [],
        ]);
    }
}
