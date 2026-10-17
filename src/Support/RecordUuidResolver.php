<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Illuminate\Database\Eloquent\Model;

final class RecordUuidResolver
{
    public static function resolve(Model $record): ?string
    {
        if (array_key_exists('uuid', $record->getAttributes())) {
            $uuid = $record->getAttribute('uuid');

            return is_string($uuid) && $uuid !== '' ? $uuid : null;
        }

        if (! $record->exists) {
            return null;
        }

        $connection = $record->getConnection();
        $table = $record->getTable();

        // Only partially loaded persisted records reach this check, so it stays
        // uncached: a cached answer would go stale after a runtime migration.
        if (! $connection->getSchemaBuilder()->hasColumn($table, 'uuid')) {
            return null;
        }

        // Read identity separately: refreshing the source would discard dirty
        // edits. The original key also survives an unsaved primary-key change.
        $uuid = $connection->table($table)
            ->where($record->getKeyName(), $record->getRawOriginal($record->getKeyName()))
            ->value('uuid');

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }
}
