<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Illuminate\Database\Eloquent\Model;

/** Reads record ids as whole numbers, whichever type the database driver returned them as. */
final class RecordKeys
{
    public static function of(Model $record): int
    {
        return self::int($record->getKey());
    }

    public static function int(mixed $id): int
    {
        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * @param  iterable<mixed>  $ids
     * @return list<int>
     */
    public static function all(iterable $ids): array
    {
        $keys = [];

        foreach ($ids as $id) {
            $keys[] = self::int($id);
        }

        return $keys;
    }
}
