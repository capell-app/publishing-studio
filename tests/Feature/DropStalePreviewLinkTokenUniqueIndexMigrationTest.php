<?php

declare(strict_types=1);

use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The tests build and drop tables; MySQL commits the test transaction on DDL.
uses(UsesIsolatedMigrationDatabase::class);

function runDropStalePreviewLinkTokenUniqueIndexMigration(): void
{
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_03_120000_drop_stale_preview_link_token_unique_index.php';
    $migration->up();
}

it('drops the token unique index an install keeps after the old widen migration ran', function (): void {
    // The shape of a MariaDB or PostgreSQL schema upgraded through the first 2026_07_12 migration:
    // token widened, its original unique index left behind, token_hash added.
    Schema::dropIfExists('preview_links');
    Schema::create('preview_links', function (Blueprint $table): void {
        $table->id();
        $table->string('token', 512)->unique();
        $table->char('token_hash', 64)->nullable()->unique();
    });

    runDropStalePreviewLinkTokenUniqueIndexMigration();

    // A fresh install has no token index, so an upgraded schema must match it. token_hash stays unique.
    expect(Schema::hasIndex('preview_links', ['token'], 'unique'))->toBeFalse()
        ->and(Schema::hasIndex('preview_links', ['token_hash'], 'unique'))->toBeTrue();

    DB::table('preview_links')->insert([
        ['token' => 'same-ciphertext', 'token_hash' => str_repeat('a', 64)],
        ['token' => 'same-ciphertext', 'token_hash' => str_repeat('b', 64)],
    ]);

    expect(DB::table('preview_links')->count())->toBe(2);
});

it('leaves a schema without the token index alone and runs again safely', function (): void {
    Schema::dropIfExists('preview_links');
    Schema::create('preview_links', function (Blueprint $table): void {
        $table->id();
        $table->text('token');
        $table->char('token_hash', 64)->nullable()->unique();
    });

    runDropStalePreviewLinkTokenUniqueIndexMigration();
    runDropStalePreviewLinkTokenUniqueIndexMigration();

    expect(Schema::hasIndex('preview_links', ['token'], 'unique'))->toBeFalse()
        ->and(Schema::hasIndex('preview_links', ['token_hash'], 'unique'))->toBeTrue();
});

it('does nothing when the preview links table does not exist', function (): void {
    Schema::dropIfExists('preview_links');

    runDropStalePreviewLinkTokenUniqueIndexMigration();

    expect(Schema::hasTable('preview_links'))->toBeFalse();
});
