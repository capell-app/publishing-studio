<?php

declare(strict_types=1);

use Capell\PublishingStudio\References\MoveRecordReferences;
use Capell\PublishingStudio\References\RecordReference;
use Capell\PublishingStudio\References\RecordReferences;
use Capell\PublishingStudio\References\RecordRule;
use Capell\PublishingStudio\Tests\Integration\Fixtures\ShadowableDraftableFixture;
use Capell\PublishingStudio\WorkspaceRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::create('reference_menus', function (Blueprint $table): void {
        $table->id();
        $table->json('items')->nullable();
    });

    WorkspaceRegistry::reset();
    WorkspaceRegistry::register(ShadowableDraftableFixture::class, rule: RecordRule::replacesLive(jsonKeys: ['fixture_id']));
    RecordReferences::reset();
    RecordReferences::register(RecordReference::json('reference_menus', 'items'));
});

afterEach(function (): void {
    Schema::dropIfExists('reference_menus');
    WorkspaceRegistry::reset();
    RecordReferences::reset();
});

it('keeps a save that lands between finding a row and moving the ids inside it', function (): void {
    $menu = DB::table('reference_menus')->insertGetId(['items' => '[{"fixture_id":4}]']);
    $saved = false;

    DB::listen(function (QueryExecuted $query) use (&$saved, $menu): void {
        if ($saved || preg_match('~^select .* from ["`]reference_menus~', $query->sql) !== 1) {
            return;
        }

        $saved = true;
        DB::table('reference_menus')->where('id', $menu)->update(['items' => '[{"fixture_id":4},{"label":"Added meanwhile"}]']);
    });

    new MoveRecordReferences()->moveJson([ShadowableDraftableFixture::class => [4 => 9]]);

    $items = DB::table('reference_menus')->value('items');

    expect($saved)->toBeTrue()
        ->and($items)->toBeString()
        ->and(json_decode(is_string($items) ? $items : '', true))
        ->toBe([['fixture_id' => 9], ['label' => 'Added meanwhile']]);
});

it('reads the rows it rewrites again once, and no others', function (): void {
    DB::table('reference_menus')->insert([
        ['items' => '[{"fixture_id":4}]'],
        ['items' => '[{"width":4}]'],
        ['items' => '[{"fixture_id":4,"label":"Second"}]'],
    ]);
    $readAgain = [];

    DB::listen(function (QueryExecuted $query) use (&$readAgain): void {
        if (preg_match('~^select .* from ["`]reference_menus["`] where ["`]id["`] in ~', $query->sql) === 1) {
            $readAgain[] = $query->sql;
        }
    });

    $moved = new MoveRecordReferences()->moveJson([ShadowableDraftableFixture::class => [4 => 9]]);

    expect($moved)->toBe(2)
        ->and($readAgain)->toHaveCount(1)
        ->and(DB::table('reference_menus')->orderBy('id')->pluck('items')->all())
        ->toBe(['[{"fixture_id":9}]', '[{"width":4}]', '[{"fixture_id":9,"label":"Second"}]']);
});
