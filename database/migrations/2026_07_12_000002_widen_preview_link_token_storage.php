<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @contract-migration-approved Expands token storage for encrypted values. */
    public function up(): void
    {
        Schema::table('preview_links', function (Blueprint $table): void {
            $table->text('token')->change();
        });
    }

    public function down(): void
    {
        Schema::table('preview_links', function (Blueprint $table): void {
            $table->string('token', 512)->change();
        });
    }
};
