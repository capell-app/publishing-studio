<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests\Fixtures;

use Capell\Core\Models\Page;
use Capell\PublishingStudio\Checks\PublishCheck;
use Capell\PublishingStudio\Checks\PublishCheckResult;
use Capell\PublishingStudio\Checks\PublishCheckSeverity;
use Capell\PublishingStudio\Models\Workspace;

/** Finds fault with every page of the workspace, and names each. */
final class MissedPublishScreenCheck implements PublishCheck
{
    public function identifier(): string
    {
        return 'screen-fixture';
    }

    public function label(): string
    {
        return 'Fixture';
    }

    public function run(Workspace $workspace): PublishCheckResult
    {
        $page = Page::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->firstOrFail();

        return new PublishCheckResult($this->identifier(), $this->label(), PublishCheckSeverity::Error, ['A link goes <b>nowhere</b>.'], [['model' => 'Page', 'uuid' => (string) $page->uuid]]);
    }
}
