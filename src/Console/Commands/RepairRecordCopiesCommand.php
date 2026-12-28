<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Console\Commands;

use Capell\PublishingStudio\Actions\RepairRecordCopiesAction;
use Illuminate\Console\Command;

final class RepairRecordCopiesCommand extends Command
{
    /** @var string */
    protected $signature = 'capell:publishing-studio:repair-copies
        {--dry-run : Report what would be repaired without making changes}';

    /** @var string */
    protected $description = 'Repair links and identities that copying or publishing in an older version left wrong. Safe to stop and run again.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $report = RepairRecordCopiesAction::run($dryRun);

        $this->components->twoColumnDetail('Records given an identity of their own', (string) $report->identified);
        $this->components->twoColumnDetail('Second live copies taken off live', (string) $report->takenOffLive);
        $this->components->twoColumnDetail('Links pointed at the live copy again', (string) $report->relinked);

        if ($report->left !== []) {
            $this->components->warn('Left alone, because the stored data does not settle it:');
            $this->table(['Type', 'Name', 'Ids', 'Why'], array_map(
                static fn (array $left): array => [$left['type'], $left['name'], implode(', ', $left['ids']), $left['reason']],
                $report->left,
            ));
        }

        $this->components->info($dryRun ? 'Dry run: nothing was changed.' : 'Done. Clear the page cache if this site stores its pages.');

        return self::SUCCESS;
    }
}
