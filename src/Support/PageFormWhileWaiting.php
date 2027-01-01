<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\Admin\Data\Pages\PageSavingLineData;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\PublishingStudio\Livewire\ApprovalNotice;
use Capell\PublishingStudio\Models\ApprovalRequest;
use Filament\Actions\Action;
use Filament\Support\Components\ComponentManager;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\View as Views;
use Illuminate\Support\HtmlString;
use Illuminate\View\View;
use Livewire\Livewire;
use LogicException;

/**
 * What the page form says differently while a request about the page waits or came back: one box above the form, and a
 * main button that says it was sent.
 */
final class PageFormWhileWaiting
{
    /**
     * Whether the page is still as it was sent. The badge beside the name knows what was typed. A choice from a list, a
     * tag taken away or a picture removed is not typed, so the form is compared with how it was last saved as well.
     */
    private const string SENT_STATE = <<<'JS_WRAP'
    {
        kept: null,
        isChanged: false,
        stopWatching: null,
        init() {
            this.keep()
            this.stopWatching = $wire.$watch('data', () => this.compare())
        },
        destroy() {
            this.stopWatching?.()
        },
        keep() {
            this.kept = JSON.stringify($wire.__instance?.canonical?.data)
            this.compare()
        },
        compare() {
            this.isChanged = JSON.stringify($wire.data) !== this.kept
        },
        get isSent() {
            const badge = document.querySelector('[data-page-editor-autosave]')

            return ! (this.isChanged || (badge && Alpine.$data(badge).isNewer) || $wire.autosavedAt)
        },
    }
    JS_WRAP;

    public static function register(): void
    {
        Views::composer('capell-admin::components.page-saving-line', self::leaveOutWhatTheBoxSays(...));

        // By name, so that a command or a public page does not load the class.
        ComponentManager::resolve()->configureUsing(Action::class, static function (Action $action): void {
            if (self::isSendForReview($action)) {
                $action->view('capell-publishing-studio::actions.send-for-review');
            }
        });
    }

    /** The button as Core made it, or dim and "Sent for review" until something is changed. */
    public static function button(Action $action): Action
    {
        $button = (clone $action)->button();
        $record = $action->getRecord();

        if (! $action->getLivewire() instanceof EditPage || ! $record instanceof Model || ! ApprovalNotice::showsForRecord($record)
            || ApprovalRequest::of($record)?->wasSentBack() !== false) {
            return $button;
        }

        $label = $action->getLabel();

        return $button
            ->label(new HtmlString(sprintf(
                '<span x-show="isSent">%s</span><span x-show="! isSent" x-cloak>%s</span>',
                e(__('capell-publishing-studio::approvals.sent')),
                $label instanceof Htmlable ? $label->toHtml() : e($label),
            )))
            ->extraAttributes([
                'x-data' => self::SENT_STATE,
                'x-on:page-editor-saved.window' => 'keep()',
                'x-bind:disabled' => 'isSent',
                'x-bind:class' => "{ 'fi-disabled': isSent }",
                'data-sent-for-review' => 'true',
            ], merge: true);
    }

    private static function isSendForReview(Action $action): bool
    {
        try {
            return $action->getName() === 'sendForReview';
        } catch (LogicException) {
            // Every action comes by here, also one that is only named afterwards.
            return false;
        }
    }

    /** The box has the link to the live page and Discard, so only a date is left for the line to say. */
    private static function leaveOutWhatTheBoxSays(View $view): void
    {
        $form = Livewire::current();
        $line = $view->getData()['line'] ?? null;

        if (! $form instanceof EditPage || ! $line instanceof PageSavingLineData || ! ApprovalNotice::showsForRecord($form->getRecord())) {
            return;
        }

        if ($line->hint === null) {
            $view->setPath(Views::getFinder()->find('capell-publishing-studio::livewire.nothing'));

            return;
        }

        $view->with('line', new PageSavingLineData(text: $line->hint, canChangeSchedule: $line->canChangeSchedule));
    }
}
