<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/**
 * Finds the row that is live now for a record something still points at.
 *
 * Every publish puts a new row live under the record's uuid and leaves the
 * replaced one behind, so whatever a draft holds for the record on its own,
 * such as its words, points at a row visitors no longer see.
 */
final readonly class LiveOwner
{
    public function __construct(private TableColumnCache $schema = new TableColumnCache) {}

    /**
     * The key of the live row, or the given key when the record has not been
     * replaced, has nothing live, or cannot be followed by uuid.
     */
    public function currentKey(string $morph, mixed $ownerKey): mixed
    {
        $ownerClass = Relation::getMorphedModel($morph) ?? $morph;

        if (! is_a($ownerClass, Model::class, true)) {
            return $ownerKey;
        }

        $owner = new $ownerClass;
        $table = $owner->getTable();
        $keyName = $owner->getKeyName();

        foreach (['uuid', 'workspace_id', 'deleted_at'] as $column) {
            if (! $this->schema->hasTable($table) || ! $this->schema->hasColumn($table, $column)) {
                return $ownerKey;
            }
        }

        // A draft's own copy is not a replaced live row.
        $uuid = DB::table($table)
            ->where($keyName, $ownerKey)
            ->where('workspace_id', 0)
            ->whereNotNull('deleted_at')
            ->value('uuid');

        if ($uuid === null || $uuid === '') {
            return $ownerKey;
        }

        return DB::table($table)
            ->where('uuid', $uuid)
            ->where('workspace_id', 0)
            ->whereNull('deleted_at')
            ->value($keyName) ?? $ownerKey;
    }
}
