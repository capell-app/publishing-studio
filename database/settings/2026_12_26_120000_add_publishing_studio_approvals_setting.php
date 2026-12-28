<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Approvals have a switch of their own for each site; one switch used to turn them on together with workspaces.
 *
 * It starts on where approvals are used: on every site while that one switch is on, and otherwise on each site with a
 * page or article that was sent for review and is still waiting, or was sent back. Everywhere else, and so on a new
 * install, it is off. Workspaces keep the switch they have.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        if ($this->migrator->exists('publishing_studio.approvals')) {
            // A settings screen saved before this ran stores the empty default. That is nobody's choice.
            $this->migrator->update('publishing_studio.approvals', fn (mixed $stored): mixed => $stored ?? $this->sitesThatUseThem());

            return;
        }

        $this->migrator->add('publishing_studio.approvals', $this->sitesThatUseThem());
    }

    /** @return array<int, true> */
    private function sitesThatUseThem(): array
    {
        return array_fill_keys($this->hasSwitchOn() ? $this->allSites() : $this->sitesWithReviews(), true);
    }

    private function hasSwitchOn(): bool
    {
        $on = false;

        if ($this->migrator->exists('publishing_studio.workspaces_enabled')) {
            $this->migrator->update('publishing_studio.workspaces_enabled', static function (mixed $stored) use (&$on): mixed {
                $on = $stored === true;

                return $stored;
            });
        }

        return $on;
    }

    /** @return list<int> */
    private function allSites(): array
    {
        $sites = TableName::resolve('sites');

        return Schema::hasTable($sites) ? $this->ids(DB::table($sites)->pluck('id')->all()) : [];
    }

    /** @return list<int> */
    private function sitesWithReviews(): array
    {
        $states = TableName::resolve('page_workflow_states');

        if (! Schema::hasTable($states)) {
            return [];
        }

        $sites = [];

        foreach (DB::table($states)->whereIn('status', ['in_review', 'changes_requested'])->pluck('page_uuid')->chunk(500) as $uuids) {
            foreach (['pages', 'articles'] as $name) {
                $records = TableName::resolve($name);

                if (Schema::hasTable($records)) {
                    $sites = [...$sites, ...DB::table($records)->whereIn('uuid', $uuids->values()->all())->whereNull('deleted_at')->distinct()->pluck('site_id')->all()];
                }
            }
        }

        return $this->ids($sites);
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<int>
     */
    private function ids(array $ids): array
    {
        return array_values(array_unique(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, array_filter($ids, is_numeric(...)))));
    }
};
