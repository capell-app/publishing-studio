<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Capell\PublishingStudio\Contracts\SettlesSettingsBetweenCopies;
use Illuminate\Database\Eloquent\Model;

/** The settings packages settle themselves when one copy of a record takes another's place. */
final class SettledSettings
{
    public static function settle(Model $incoming, Model $outgoing, bool $isRestore): void
    {
        // Not every kind of draftable record has settings.
        if (! array_key_exists('meta', $incoming->getAttributes())) {
            return;
        }

        $before = $incoming->getAttribute('meta');

        if ($before !== null && ! is_array($before)) {
            return;
        }

        $meta = $before ?? [];

        foreach (self::all() as $settles) {
            $value = $settles->settle($incoming, $outgoing, $isRestore);

            if ($value === null) {
                unset($meta[$settles->settingsKey()]);
            } else {
                $meta[$settles->settingsKey()] = $value;
            }
        }

        if ($meta === ($before ?? [])) {
            return;
        }

        $incoming->setAttribute('meta', $meta);
        $incoming->newQueryWithoutScopes()->toBase()
            ->where($incoming->getKeyName(), $incoming->getKey())
            ->update(['meta' => $incoming->getAttributes()['meta']]);
        $incoming->syncOriginalAttribute('meta');
    }

    /**
     * The stored settings without the ones packages settle. Always written again when there are any, because databases
     * space JSON differently from PHP.
     */
    public static function without(string $storedMeta): ?string
    {
        $keys = array_map(static fn (SettlesSettingsBetweenCopies $settles): string => $settles->settingsKey(), self::all());
        $meta = $keys === [] ? null : json_decode($storedMeta, true);

        if (! is_array($meta)) {
            return $storedMeta;
        }

        $others = array_diff_key($meta, array_flip($keys));

        return $others === [] ? null : json_encode($others, JSON_THROW_ON_ERROR);
    }

    /** @return list<SettlesSettingsBetweenCopies> */
    private static function all(): array
    {
        return array_values(array_filter(
            iterator_to_array(app()->tagged(SettlesSettingsBetweenCopies::TAG), false),
            static fn (mixed $settles): bool => $settles instanceof SettlesSettingsBetweenCopies,
        ));
    }
}
