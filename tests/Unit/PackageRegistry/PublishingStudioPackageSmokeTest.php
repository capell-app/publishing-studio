<?php

declare(strict_types=1);

use Capell\PublishingStudio\Console\Commands\InstallCommand;
use Capell\Tests\Support\OwnedTestbenchSkeleton;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;

it('discovers install-time commands during an HTTP bootstrap', function (): void {
    $root = dirname(__DIR__, 5);
    // The Testbench CLI copies its configuration and a .env into whichever skeleton it boots,
    // and an interrupted run leaves them behind. Boot an owned copy, never the shared one.
    // Booting every installed package's providers needs more than PHP's 128M default; the
    // variables order exposes APP_BASE_PATH to Testbench through $_ENV.
    $process = new Process([
        PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'variables_order=EGPCS', $root . '/vendor/bin/testbench', 'list', '--format=json',
    ], $root, ['APP_RUNNING_IN_CONSOLE' => 'false', 'APP_BASE_PATH' => OwnedTestbenchSkeleton::path()]);
    $process->setTimeout(30)->mustRun();

    $commands = capell_json_array($process->getOutput())['commands'] ?? [];
    throw_unless(is_array($commands), RuntimeException::class, 'The command list must be an array.');
    expect(collect($commands)->pluck('name')->all())->toContain('capell:publishing-studio-install');
});

it('advertises the registered install command in its manifest', function (): void {
    /** @var array{commands: array{install: string}, contributes: list<array{type: string, class: string, commands?: list<string>, commandClasses?: list<string>}>} $manifest */
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $contributions = array_values(array_filter(
        $manifest['contributes'],
        static fn (array $contribution): bool => $contribution['type'] === 'console-command',
    ));

    expect($manifest['commands']['install'])->toBe('capell:publishing-studio-install')
        ->and($contributions)->toHaveCount(1)
        ->and($contributions[0]['commands'] ?? [])->toContain('capell:publishing-studio-install')
        ->and($contributions[0]['commandClasses'] ?? [])->toContain(InstallCommand::class)
        ->and(Artisan::all()['capell:publishing-studio-install']->getName())->toBe($manifest['commands']['install']);
});
