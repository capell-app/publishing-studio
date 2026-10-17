<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests\Fixtures;

use Capell\PublishingStudio\DryRunReport;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Publisher;
use Override;

final class ReadinessPublisher extends Publisher
{
    public function __construct(private readonly DryRunReport $report)
    {
        parent::__construct();
    }

    #[Override]
    public function dryRun(Workspace $workspace, bool $bypassWindow = false): DryRunReport
    {
        return $this->report;
    }
}
