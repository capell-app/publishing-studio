<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Models\PublishingRevision;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ResolveLatestPublishingRevisionAction
{
    use AsFake;
    use AsObject;

    public function handle(Model $revisionable): ?PublishingRevision
    {
        return ListPublishingRevisionsAction::run($revisionable)->first();
    }
}
