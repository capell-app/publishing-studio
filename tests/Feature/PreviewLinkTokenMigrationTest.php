<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('widens legacy preview token storage before encrypting populated rows', function (): void {
    Schema::dropIfExists('preview_links');
    Schema::create('preview_links', function (Blueprint $table): void {
        $table->id();
        $table->string('token', 64)->unique();
    });

    $token = str_repeat('a', 48);
    DB::table('preview_links')->insert(['token' => $token]);

    $widen = require dirname(__DIR__, 2) . '/database/migrations/2026_07_12_000000_widen_preview_link_token_before_encryption.php';
    $protect = require dirname(__DIR__, 2) . '/database/migrations/2026_07_12_000001_protect_preview_link_tokens.php';

    $widen->up();
    $protect->up();

    $row = DB::table('preview_links')->first();

    // MySQL cannot keep a unique index on TEXT, so the widen step must drop it first.
    expect(Schema::getColumnType('preview_links', 'token'))->toBe('text')
        ->and(Schema::hasIndex('preview_links', ['token'], 'unique'))->toBeFalse()
        ->and($row?->token)->not->toBe($token)
        ->and(Crypt::decryptString((string) $row?->token))->toBe($token)
        ->and($row?->token_hash)->toBe(hash('sha256', $token));
});
