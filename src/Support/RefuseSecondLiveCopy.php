<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Publishing a copy of a page or an article puts the one it replaces in the bin. Restored from there, both would be
 * live, and the next publish could not tell which one it replaces.
 */
final class RefuseSecondLiveCopy
{
    public static function allows(Model $record): bool
    {
        $uuid = RecordUuidResolver::resolve($record);

        if ($uuid === null || RecordKeys::int($record->getAttribute('workspace_id') ?? 0) !== 0) {
            return true;
        }

        $isLiveElsewhere = $record::query()
            ->withoutGlobalScopes()
            ->where('uuid', $uuid)
            ->where('workspace_id', 0)
            ->whereNull('deleted_at')
            ->whereKeyNot($record->getKey())
            ->exists();

        $name = $record->getAttribute('name');

        if ($isLiveElsewhere && Filament::getCurrentPanel() !== null) {
            Notification::make('replaced-copy-stays-in-bin')
                ->warning()
                ->title(__('capell-publishing-studio::workspace.replaced_copy.title', ['page' => is_string($name) ? e($name) : '']))
                ->body(__('capell-publishing-studio::workspace.replaced_copy.body'))
                ->persistent()
                ->send();
        }

        return ! $isLiveElsewhere;
    }
}
