<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

/**
 * Stores the ids a version's manifest holds for a model as inclusive ranges, so the stored JSON grows with the gaps
 * in a table's ids rather than with every row, while each version still records the exact set that was live.
 *
 * Manifests written before this format hold a plain list of ids. Both shapes decode to the same sorted list.
 */
final class ManifestIds
{
    /**
     * @param  array<mixed>  $ids
     * @return array{ranges: list<array{0: int, 1: int}>}
     */
    public static function encode(array $ids): array
    {
        $sorted = array_values(array_unique(array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            $ids,
        )));
        sort($sorted);

        $ranges = [];
        $start = null;
        $previous = null;

        foreach ($sorted as $id) {
            if ($start === null || $previous === null) {
                $start = $previous = $id;

                continue;
            }

            if ($id === $previous + 1) {
                $previous = $id;

                continue;
            }

            $ranges[] = [$start, $previous];
            $start = $previous = $id;
        }

        if ($start !== null && $previous !== null) {
            $ranges[] = [$start, $previous];
        }

        return ['ranges' => $ranges];
    }

    /**
     * @return list<int>
     */
    public static function decode(mixed $stored): array
    {
        if (! is_array($stored)) {
            return [];
        }

        if (! array_key_exists('ranges', $stored)) {
            $ids = array_values(array_unique(array_map(
                static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
                $stored,
            )));
            sort($ids);

            return $ids;
        }

        $ranges = $stored['ranges'];
        $ids = [];

        foreach (is_array($ranges) ? $ranges : [] as $range) {
            if (! is_array($range) || ! is_numeric($range[0] ?? null) || ! is_numeric($range[1] ?? null)) {
                continue;
            }

            foreach (range((int) $range[0], (int) $range[1]) as $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
