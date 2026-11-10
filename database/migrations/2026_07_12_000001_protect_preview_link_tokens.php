<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn(TableName::resolve('preview_links'), 'token_hash')) {
            Schema::table(TableName::resolve('preview_links'), function (Blueprint $table): void {
                $table->char('token_hash', 64)->nullable()->unique()->after('token');
            });
        }

        DB::table(TableName::resolve('preview_links'))->select(['id', 'token'])->whereNull('token_hash')->orderBy('id')->each(function (object $row): void {
            $token = is_string($row->token ?? null) ? $row->token : '';

            DB::table(TableName::resolve('preview_links'))->where('id', $row->id)->update([
                'token' => Crypt::encryptString($token),
                'token_hash' => hash('sha256', $token),
            ]);
        });
    }

    public function down(): void
    {
        DB::table(TableName::resolve('preview_links'))->select(['id', 'token'])->orderBy('id')->each(function (object $row): void {
            DB::table(TableName::resolve('preview_links'))->where('id', $row->id)->update([
                'token' => Crypt::decryptString((string) $row->token),
            ]);
        });

        Schema::table(TableName::resolve('preview_links'), function (Blueprint $table): void {
            $table->dropUnique(['token_hash']);
            $table->dropColumn('token_hash');
        });
    }
};
