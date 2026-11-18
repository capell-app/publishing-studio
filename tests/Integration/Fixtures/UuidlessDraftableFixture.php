<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests\Integration\Fixtures;

use Capell\PublishingStudio\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string|null $slug
 */
class UuidlessDraftableFixture extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $table = 'uuidless_draftable_fixtures';

    protected $fillable = ['name', 'workspace_id', 'shadowed_by_workspace_id'];
}
