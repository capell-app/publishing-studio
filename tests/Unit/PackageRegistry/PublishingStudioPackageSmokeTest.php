<?php

declare(strict_types=1);

use Capell\PublishingStudio\Console\Commands\InstallCommand;
use Capell\PublishingStudio\Providers\ConsoleServiceProvider;
use Capell\PublishingStudio\Providers\PublishingStudioServiceProvider;

it('publishing-studio service provider class exists in new namespace', function (): void {
    expect(class_exists(PublishingStudioServiceProvider::class))->toBeTrue();
});

it('discovers the console provider for install-time commands', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true);
    $provider = file_get_contents(dirname(__DIR__, 3) . '/src/Providers/ConsoleServiceProvider.php');

    expect($composer['extra']['laravel']['providers'])
        ->toContain(PublishingStudioServiceProvider::class)
        ->toContain(ConsoleServiceProvider::class)
        ->and($provider)
        ->toContain('$this->commands([')
        ->not->toMatch('/if\s*\(\s*\$this->app->runningInConsole\(\)\s*\)\s*\{\s*\$this->commands\s*\(\s*\[/');
});

it('advertises the registered install command in its manifest', function (): void {
    /** @var array{commands: array{install: string}, contributes: list<array{type: string, class: string, commands?: list<string>, commandClasses?: list<string>}>} $manifest */
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $contributions = array_values(array_filter(
        $manifest['contributes'],
        static fn (array $contribution): bool => $contribution['type'] === 'console-command',
    ));
    $provider = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Providers/ConsoleServiceProvider.php');

    expect($manifest['commands']['install'])->toBe('capell:publishing-studio-install')
        ->and($contributions)->toHaveCount(1)
        ->and($contributions[0]['commands'] ?? [])->toContain('capell:publishing-studio-install')
        ->and($contributions[0]['commandClasses'] ?? [])->toContain(InstallCommand::class)
        ->and($provider)->toContain('InstallCommand::class');
});
