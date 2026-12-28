<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use stdClass;

/**
 * Rewrites record ids inside decoded JSON: a `..._type` and `..._id` pair, and
 * the bare keys a record type declares, such as `page_id` or a `page_ids` list.
 */
final readonly class JsonReferences
{
    /**
     * @param  array<string, array<int, int>>  $byType  old id to new id, by every name the type is stored under
     * @param  array<string, array<int, int>>  $byKey  old id to new id, by bare key
     */
    public function __construct(private array $byType, private array $byKey) {}

    /** Returns the changed JSON, or null when it refers to none of the records. */
    public function rewrite(string $json): ?string
    {
        $decoded = json_decode($json);

        if (! $decoded instanceof stdClass && ! is_array($decoded)) {
            return null;
        }

        $changed = false;
        $this->walk($decoded, $changed);

        return $changed ? json_encode($decoded, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) : null;
    }

    /** @param  array<array-key, mixed>|stdClass  $node */
    private function walk(array|stdClass &$node, bool &$changed): void
    {
        foreach (array_keys((array) $node) as $key) {
            if ($node instanceof stdClass) {
                $value = &$node->{$key};
            } else {
                $value = &$node[$key];
            }

            $moves = is_string($key) && $node instanceof stdClass ? $this->movesFor($node, $key) : [];

            if ($moves !== [] && is_array($value)) {
                $value = $this->rewriteList($value, $moves, $changed);
            } elseif ($moves !== [] && isset($moves[$this->id($value)])) {
                $value = $this->replacement($value, $moves);
                $changed = true;
            } elseif (is_array($value) || $value instanceof stdClass) {
                $this->walk($value, $changed);
            }

            unset($value);
        }
    }

    /** @return array<int, int> */
    private function movesFor(stdClass $node, string $key): array
    {
        $typeKey = str_ends_with($key, '_id') ? substr($key, 0, -3) . '_type' : null;

        if ($typeKey !== null && is_string($node->{$typeKey} ?? null) && $node->{$typeKey} !== '') {
            return $this->byType[$node->{$typeKey}] ?? [];
        }

        return $this->byKey[$key] ?? [];
    }

    /**
     * @param  array<array-key, mixed>  $list
     * @param  array<int, int>  $moves
     * @return array<array-key, mixed>
     */
    private function rewriteList(array $list, array $moves, bool &$changed): array
    {
        if (! array_any($list, fn (mixed $id): bool => isset($moves[$this->id($id)]))) {
            return $list;
        }

        $changed = true;

        return array_values(array_unique(array_map(fn (mixed $id): mixed => $this->replacement($id, $moves), $list), SORT_REGULAR));
    }

    /** @param  array<int, int>  $moves */
    private function replacement(mixed $id, array $moves): mixed
    {
        $new = $moves[$this->id($id)] ?? null;

        return match (true) {
            $new === null => $id,
            is_string($id) => (string) $new,
            default => $new,
        };
    }

    private function id(mixed $value): int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
    }
}
