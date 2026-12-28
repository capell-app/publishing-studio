<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Tests\Integration\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Creates the tables before the test's transaction opens: on MariaDB, creating one inside it ends the transaction. */
trait PreparesRollbackFixtureTables
{
    public function beginDatabaseTransaction(): void
    {
        foreach (['workspace_draftable_fixtures' => false, 'shadowable_draftable_fixtures' => true] as $name => $hasBin) {
            if (Schema::hasTable($name)) {
                continue;
            }

            Schema::create($name, function (Blueprint $table) use ($hasBin): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id')->default(0)->index();
                $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
                $table->uuid('uuid');
                $table->string('name');
                $table->timestamps();

                if ($hasBin) {
                    $table->softDeletes();
                }
            });
        }

        parent::beginDatabaseTransaction();
    }
}
