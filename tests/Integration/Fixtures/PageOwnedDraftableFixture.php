<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests\Integration\Fixtures;

use Capell\PublishingStudio\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * A draftable row owned by a page through the `pageable` morph, shaped like
 * Layout Builder's widget assets, so publish tests can cover a layout-only
 * change without loading Layout Builder.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $uuid
 * @property string $pageable_type
 * @property int $pageable_id
 * @property string $container
 */
class PageOwnedDraftableFixture extends Model
{
    use BelongsToWorkspace;

    protected $table = 'page_owned_draftable_fixtures';

    protected $fillable = ['uuid', 'workspace_id', 'shadowed_by_workspace_id', 'pageable_type', 'pageable_id', 'container'];
}
