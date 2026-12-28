<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Concerns;

use Capell\PublishingStudio\Data\PublishBlockerData;
use Filament\Notifications\Notification;

/** Says what stops a workspace from going live, with a link to each page it is about. */
trait ListsPublishBlockers
{
    /** @param  list<PublishBlockerData>  $blockers */
    protected function notifyBlockers(string $title, string $intro, array $blockers): void
    {
        $items = '';

        foreach ($blockers as $blocker) {
            $items .= '<li>' . e($blocker->message);

            foreach ($blocker->pages as $page) {
                $label = e((string) __('capell-publishing-studio::scheduler.blockers.open_page', ['page' => $page['name']]));
                $items .= ' ' . ($page['url'] === null ? $label : '<a class="underline" href="' . e($page['url']) . '">' . $label . '</a>');
            }

            $items .= '</li>';
        }

        Notification::make()
            ->title($title)
            ->body('<p>' . e($intro) . '</p><ul class="list-disc ps-4">' . $items . '</ul>')
            ->danger()
            ->persistent()
            ->send();
    }
}
