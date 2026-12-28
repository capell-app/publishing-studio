<?php

declare(strict_types=1);

use Capell\PublishingStudio\References\JsonReferences;

it('rewrites the ids of replaced records wherever JSON holds them, and nothing else', function (string $json, ?string $expected): void {
    $references = new JsonReferences(byType: ['page' => [4 => 9]], byKey: ['page_id' => [4 => 9], 'page_ids' => [4 => 9]]);

    expect($references->rewrite($json))->toBe($expected);
})->with([
    'a type and id pair' => ['{"items":[{"pageable_type":"page","pageable_id":4,"label":"4"}]}', '{"items":[{"pageable_type":"page","pageable_id":9,"label":"4"}]}'],
    'an id kept as text' => ['{"page_id":"4"}', '{"page_id":"9"}'],
    'a list, without repeating an id it had' => ['{"page_ids":[1,4,9]}', '{"page_ids":[1,9]}'],
    'a record of another type' => ['{"pageable_type":"article","pageable_id":4}', null],
    'a number that is not an id' => ['{"width":4,"page_id":40}', null],
    'an empty object stays an object' => ['{"page_id":4,"settings":{}}', '{"page_id":9,"settings":{}}'],
    'something that is not JSON' => ['4', null],
]);
