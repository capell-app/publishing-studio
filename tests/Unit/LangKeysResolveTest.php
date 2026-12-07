<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Lang;
use Symfony\Component\Finder\Finder;

/**
 * Every full translation key the package names in its code or views resolves in each shipped
 * locale, so the admin never shows a raw key such as `workspace.settings.group`.
 *
 * @return list<string>
 */
function publishingStudioLiteralLangKeys(): array
{
    $root = dirname(__DIR__, 2);
    $files = array_map(static fn (string $path): string => basename($path, '.php'), glob($root . '/resources/lang/en/*.php') ?: []);
    $keys = [];

    foreach (Finder::create()->files()->in([$root . '/src', $root . '/resources/views'])->name(['*.php']) as $file) {
        preg_match_all("/'(capell-publishing-studio::[a-z0-9_.-]+)'/", $file->getContents(), $matches);
        $keys = [...$keys, ...array_filter($matches[1], static function (string $key) use ($files): bool {
            // A key built at runtime ends in its prefix; a view or component name shares the namespace but names no lang file.
            $path = substr($key, strlen('capell-publishing-studio::'));

            return ! str_ends_with($key, '.') && ! str_ends_with($key, '_') && str_contains($path, '.')
                && in_array(strstr($path, '.', true), $files, true);
        })];
    }

    $keys = array_values(array_unique($keys));
    sort($keys);

    return $keys;
}

it('resolves every translation key the package names', function (string $locale): void {
    $missing = array_values(array_filter(
        publishingStudioLiteralLangKeys(),
        static fn (string $key): bool => ! Lang::hasForLocale($key, $locale),
    ));

    expect(publishingStudioLiteralLangKeys())->not->toBeEmpty()
        ->and($missing)->toBe([]);
})->with(['en', 'de']);
