<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Filament\Widgets;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\PublishingStudio\Actions\DashboardReports\BuildVisibleEditorialCalendarEventsAction;
use Capell\PublishingStudio\Data\EditorialCalendarEventData;
use Capell\PublishingStudio\Filament\Pages\ScheduledPublishingPage;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Override;

final class ContentSchedulerCalendarFilamentWidget extends Widget
{
    protected string $view = 'capell-publishing-studio::widgets.content-scheduler-calendar';

    protected int|string|array $columnSpan = 'full';

    #[Override]
    public static function canView(): bool
    {
        $page = FilamentShield::getPages()[ScheduledPublishingPage::class] ?? null;
        $permission = $page === null ? null : array_key_first($page['permissions']);

        return is_string($permission) && $permission !== ''
            && CapellAbility::allows($permission);
    }

    /**
     * @return Collection<string, Collection<int, EditorialCalendarEventData>>
     */
    #[Computed]
    public function eventsByDate(): Collection
    {
        abort_unless(self::canView(), 403);

        return BuildVisibleEditorialCalendarEventsAction::run()
            ->groupBy(fn (EditorialCalendarEventData $event): string => $event->startsAt->format('Y-m-d'));
    }
}
