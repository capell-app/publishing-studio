<?php

declare(strict_types=1);

use Capell\PublishingStudio\Support\ManifestIds;

it('stores consecutive ids as ranges and keeps gaps', function (): void {
    expect(ManifestIds::encode([5, 1, 2, 3, 9, 10, 3]))->toBe(['ranges' => [[1, 3], [5, 5], [9, 10]]])
        ->and(ManifestIds::encode([]))->toBe(['ranges' => []])
        ->and(ManifestIds::encode(['7', 8]))->toBe(['ranges' => [[7, 8]]]);
});

it('decodes exactly the ids that were encoded', function (array $ids): void {
    $expected = array_values(array_unique($ids));
    sort($expected);

    expect(ManifestIds::decode(ManifestIds::encode($ids)))->toBe($expected);
})->with([
    'empty' => [[]],
    'one id' => [[42]],
    'run with gaps' => [[1, 2, 3, 7, 8, 20]],
    'unordered with duplicates' => [[9, 3, 3, 4, 100, 99]],
]);

it('reads the plain id lists older versions stored', function (): void {
    expect(ManifestIds::decode([3, 1, 2, 2]))->toBe([1, 2, 3])
        ->and(ManifestIds::decode(null))->toBe([])
        ->and(ManifestIds::decode('broken'))->toBe([]);
});

it('keeps the stored size independent of how many rows are live', function (): void {
    $encoded = ManifestIds::encode(range(1, 50_000));

    expect($encoded)->toBe(['ranges' => [[1, 50_000]]])
        ->and(strlen((string) json_encode($encoded)))->toBeLessThan(40)
        ->and(count(ManifestIds::decode($encoded)))->toBe(50_000);
});
