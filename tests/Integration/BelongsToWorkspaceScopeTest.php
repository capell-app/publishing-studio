<?php

declare(strict_types=1);

use Capell\Core\Events\DatabaseSchemaChanged;
use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Tests\Integration\Fixtures\WorkspaceDraftableFixture;
use Capell\PublishingStudio\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
    });

    WorkspaceContext::clear();
});

afterEach(function (): void {
    Schema::dropIfExists('workspace_draftable_fixtures');
    WorkspaceContext::clear();
});

function makeDraftableRow(int $workspaceId, string $name): WorkspaceDraftableFixture
{
    return WorkspaceDraftableFixture::query()
        ->withoutGlobalScopes()
        ->create([
            'workspace_id' => $workspaceId,
            'uuid' => (string) Str::uuid(),
            'name' => $name,
        ]);
}

it('filters to live rows by default when no workspace is active', function (): void {
    makeDraftableRow(0, 'live-only');
    makeDraftableRow(123, 'workspace-copy');

    $rows = WorkspaceDraftableFixture::query()->pluck('name')->all();

    expect($rows)->toBe(['live-only']);
});

it('skips workspace filtering before workspace columns are migrated', function (): void {
    Schema::dropIfExists('workspace_draftable_fixtures');

    Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
    });

    Model::clearBootedModels();

    WorkspaceDraftableFixture::query()->create([
        'uuid' => (string) Str::uuid(),
        'name' => 'pending-migration',
    ]);

    $workspace = new Workspace;
    $workspace->forceFill(['id' => 123]);
    WorkspaceContext::set($workspace);

    $rows = WorkspaceDraftableFixture::query()->pluck('name')->all();

    expect($rows)->toBe(['pending-migration']);
});

it('fails closed when only one workspace column has been migrated', function (string $partialColumn): void {
    Schema::dropIfExists('workspace_draftable_fixtures');

    Schema::create('workspace_draftable_fixtures', function (Blueprint $table) use ($partialColumn): void {
        $table->id();
        $table->unsignedBigInteger($partialColumn)->default(0)->index();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
    });

    Model::clearBootedModels();

    $workspace = new Workspace;
    $workspace->forceFill(['id' => 123]);
    WorkspaceContext::set($workspace);

    expect(fn (): array => WorkspaceDraftableFixture::query()->pluck('name')->all())
        ->toThrow(LogicException::class, 'incomplete workspace columns');
})->with([
    'workspace_id',
    'shadowed_by_workspace_id',
]);

it('flushes memoized workspace column detection when the database schema changes', function (object $event): void {
    WorkspaceDraftableFixture::query()->count();

    Schema::dropIfExists('workspace_draftable_fixtures');
    Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
    });

    event($event);
    Model::clearBootedModels();

    WorkspaceDraftableFixture::query()->create([
        'uuid' => (string) Str::uuid(),
        'name' => 'rebuilt-without-workspace-columns',
    ]);

    $workspace = new Workspace;
    $workspace->forceFill(['id' => 123]);
    WorkspaceContext::set($workspace);

    expect(WorkspaceDraftableFixture::query()->pluck('name')->all())
        ->toBe(['rebuilt-without-workspace-columns']);
})->with([
    'by the installer' => [new DatabaseSchemaChanged],
    'by migrate on its own' => [new MigrationsEnded('up')],
]);

it('shows no copy of a workspace once migrate has added the columns to a table that was read before', function (): void {
    Schema::dropIfExists('workspace_draftable_fixtures');
    Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
    });
    event(new DatabaseSchemaChanged);
    WorkspaceDraftableFixture::query()->count();

    Schema::table('workspace_draftable_fixtures', function (Blueprint $table): void {
        $table->unsignedBigInteger('workspace_id')->default(0)->index();
        $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0)->index();
    });
    event(new MigrationsEnded('up'));

    makeDraftableRow(0, 'live');
    makeDraftableRow(123, 'copy in a workspace');

    expect(WorkspaceDraftableFixture::query()->pluck('name')->all())->toBe(['live']);
});

it('inspects only the queried table and memoizes its workspace columns', function (): void {
    $schemaInspectionQueries = 0;

    DB::listen(function (QueryExecuted $query) use (&$schemaInspectionQueries): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'information_schema.columns') || str_contains($sql, 'pragma')) {
            $schemaInspectionQueries++;
        }
    });

    WorkspaceDraftableFixture::query()->count();
    WorkspaceDraftableFixture::query()->count();
    WorkspaceDraftableFixture::query()->count();

    expect($schemaInspectionQueries)->toBe(1);
});

it('partitions workspace column detection by the connection table prefix', function (): void {
    $connection = DB::connection();
    $originalPrefix = $connection->getTablePrefix();
    $prefixes = [
        'a' . Str::lower(Str::random(4)) . '_',
        'b' . Str::lower(Str::random(4)) . '_',
    ];

    try {
        $connection->setTablePrefix($prefixes[0]);
        Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id')->default(0);
            $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0);
            $table->uuid('uuid');
            $table->string('name');
            $table->timestamps();
        });

        Model::clearBootedModels();
        expect(WorkspaceDraftableFixture::query()->count())->toBe(0);

        $connection->setTablePrefix($prefixes[1]);
        Schema::create('workspace_draftable_fixtures', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid');
            $table->string('name');
            $table->timestamps();
        });

        Model::clearBootedModels();
        expect(WorkspaceDraftableFixture::query()->count())->toBe(0);
    } finally {
        foreach ($prefixes as $prefix) {
            $connection->setTablePrefix($prefix);
            Schema::dropIfExists('workspace_draftable_fixtures');
        }

        $connection->setTablePrefix($originalPrefix);
        Model::clearBootedModels();
    }
});

it('does not reuse workspace column detection after a same-name connection rebind', function (): void {
    $connectionName = 'workspace_scope_rebind_' . Str::lower(Str::random(6));

    // A file-backed sqlite connection, not the configured mysql one. The
    // behaviour under test - that workspace-column detection is not reused
    // across a purge/rebind of the same connection name - is driver
    // independent, so requiring a live MySQL made this the one test in the
    // package that failed purely on where it was run. An in-memory sqlite
    // database cannot stand in: purging the connection discards it, and the
    // test needs the rebuilt table to survive the rebind.
    $databaseFile = tempnam(sys_get_temp_dir(), 'capell_workspace_rebind_');
    $connectionConfig = [
        'driver' => 'sqlite',
        'database' => $databaseFile,
        'prefix' => '',
        'foreign_key_constraints' => false,
    ];
    $prefix = 'r' . Str::lower(Str::random(3)) . '_';
    $tableName = 'workspace_scope_rebind_fixture';

    config()->set("database.connections.{$connectionName}", $connectionConfig);
    DB::purge($connectionName);

    try {
        $firstConnection = DB::connection($connectionName);
        $firstConnection->setTablePrefix($prefix);
        $firstSchema = $firstConnection->getSchemaBuilder();
        $firstSchema->create($tableName, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id')->default(0);
            $table->unsignedBigInteger('shadowed_by_workspace_id')->default(0);
            $table->uuid('uuid');
            $table->string('name');
            $table->timestamps();
        });

        $firstModel = new WorkspaceDraftableFixture;
        $firstModel->setConnection($connectionName);
        $firstModel->setTable($tableName);

        expect($firstModel->newQuery()->count())->toBe(0);

        $firstSchema->drop($tableName);
        $firstSchema->create($tableName, function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid');
            $table->string('name');
            $table->timestamps();
        });

        DB::purge($connectionName);

        $secondConnection = DB::connection($connectionName);
        $secondConnection->setTablePrefix($prefix);
        $secondModel = new WorkspaceDraftableFixture;
        $secondModel->setConnection($connectionName);
        $secondModel->setTable($tableName);

        // The logical connection configuration is unchanged, but purge/rebind
        // supplied a new live PDO. The new connection must inspect the rebuilt
        // table rather than reusing the first connection's positive result.
        expect($secondModel->newQuery()->count())->toBe(0);
    } finally {
        $cleanupConnection = DB::connection($connectionName);
        $cleanupConnection->setTablePrefix($prefix);
        $cleanupConnection->getSchemaBuilder()->dropIfExists($tableName);
        DB::purge($connectionName);
        config()->set("database.connections.{$connectionName}");

        if (is_string($databaseFile) && is_file($databaseFile)) {
            @unlink($databaseFile);
        }
    }
});

it('unions live and active workspace rows when a workspace is active', function (): void {
    $workspace = Workspace::factory()->create();

    // Seed rows with context cleared so BelongsToWorkspace's `creating` hook
    // doesn't auto-stamp the intended live row with the workspace id.
    makeDraftableRow(0, 'live-only');
    makeDraftableRow($workspace->id, 'workspace-copy');
    makeDraftableRow(999, 'other-workspace');

    WorkspaceContext::set($workspace);

    $names = WorkspaceDraftableFixture::query()->pluck('name')->all();

    expect($names)->toEqualCanonicalizing(['live-only', 'workspace-copy']);
});

it('live scope always matches only the live rows', function (): void {
    $workspace = Workspace::factory()->create();

    // Seed live + workspace rows first, then activate the context. The
    // `creating` hook would otherwise stamp the workspace id onto the live
    // row the moment a workspace is active.
    makeDraftableRow(0, 'live');
    makeDraftableRow($workspace->id, 'draft');

    WorkspaceContext::set($workspace);

    $live = WorkspaceDraftableFixture::query()->live()->pluck('name')->all();

    expect($live)->toBe(['live']);
});

it('inWorkspace scope filters to a specific workspace id', function (): void {
    makeDraftableRow(0, 'live');
    makeDraftableRow(50, 'draft-in-50');
    makeDraftableRow(60, 'draft-in-60');

    $names = WorkspaceDraftableFixture::query()
        ->withoutWorkspaceScope()
        ->inWorkspace(50)
        ->pluck('name')
        ->all();

    expect($names)->toBe(['draft-in-50']);
});

it('forContext returns live + workspace rows when given a workspace', function (): void {
    $workspace = Workspace::factory()->create();

    makeDraftableRow(0, 'live');
    makeDraftableRow($workspace->id, 'in-workspace');
    makeDraftableRow(5000, 'elsewhere');

    $names = WorkspaceDraftableFixture::query()
        ->withoutWorkspaceScope()
        ->forContext($workspace)
        ->pluck('name')
        ->all();

    expect($names)->toEqualCanonicalizing(['live', 'in-workspace']);
});

it('forContext falls back to live only when given null', function (): void {
    makeDraftableRow(0, 'live');
    makeDraftableRow(500, 'draft');

    $names = WorkspaceDraftableFixture::query()
        ->withoutWorkspaceScope()
        ->forContext(null)
        ->pluck('name')
        ->all();

    expect($names)->toBe(['live']);
});

it('isLive and isInWorkspace reflect the workspace_id column value', function (): void {
    $liveRow = makeDraftableRow(0, 'live');
    $draftRow = makeDraftableRow(42, 'draft');

    expect($liveRow->isLive())->toBeTrue()
        ->and($liveRow->isInWorkspace())->toBeFalse()
        ->and($draftRow->isLive())->toBeFalse()
        ->and($draftRow->isInWorkspace())->toBeTrue();
});

it('describes the table the query actually reads, not the table the model maps to', function (): void {
    // Morph resolution and page-variation registration let a draftable model be
    // pointed at a different underlying table via `from(... as ...)`. The scope
    // has to notice that the queried relation is `unworkspaced_rows`, which has
    // no workspace columns, rather than qualifying a predicate against the
    // model's own table and emitting a column that does not exist.
    Schema::create('unworkspaced_rows', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid');
        $table->string('name');
        $table->timestamps();
    });

    DB::table('unworkspaced_rows')->insert([
        'uuid' => (string) Str::uuid(),
        'name' => 'aliased-row',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $workspace = Workspace::factory()->create();
    WorkspaceContext::set($workspace);

    try {
        $names = WorkspaceDraftableFixture::query()
            ->from('unworkspaced_rows as workspace_draftable_fixtures')
            ->pluck('name')
            ->all();

        expect($names)->toBe(['aliased-row']);
    } finally {
        Schema::dropIfExists('unworkspaced_rows');
    }
});

it('qualifies workspace predicates with the alias the query actually reads', function (): void {
    $workspace = Workspace::factory()->create();

    makeDraftableRow(0, 'live-row');
    makeDraftableRow($workspace->id, 'workspace-row');
    makeDraftableRow(999, 'other-workspace-row');

    WorkspaceContext::set($workspace);

    $names = WorkspaceDraftableFixture::query()
        ->from('workspace_draftable_fixtures as draftables')
        ->orderBy('name')
        ->pluck('name')
        ->all();

    expect($names)->toBe(['live-row', 'workspace-row']);
});

it('fails closed when the query source is a derived expression', function (): void {
    $this->expectException(LogicException::class);
    $this->expectExceptionMessage('cannot apply to a derived query source');

    WorkspaceDraftableFixture::query()
        ->fromSub(
            DB::table('workspace_draftable_fixtures')->select(['id', 'name']),
            'draftables',
        )
        ->get();
});
