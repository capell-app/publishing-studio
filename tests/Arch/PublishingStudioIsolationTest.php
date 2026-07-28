<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('core only references publishing studio through its approved public seams', function (): void {
    $repositoryRoot = dirname(__DIR__, 4);
    $configuredCoreRoot = getenv('CAPELL_RELEASE_CORE_ROOT');
    $corePaths = is_string($configuredCoreRoot) && $configuredCoreRoot !== ''
        ? [$configuredCoreRoot . '/packages/core/src', $configuredCoreRoot . '/src']
        : [];
    $corePaths[] = dirname($repositoryRoot) . '/capell-4/packages/core/src';
    $corePaths[] = $repositoryRoot . '/vendor/capell-app/core/src';
    $corePath = array_find($corePaths, static fn (string $path): bool => is_dir($path));

    if (! is_string($corePath)) {
        throw new RuntimeException('Unable to locate Capell Core source for the architecture boundary check.');
    }

    $approvedFiles = [
        'Console/Commands/DoctorCommand.php',
        'Models/Page.php',
        'Observers/PageUrlObserver.php',
        'Support/Upgrade/EnsureMorphMapUpgradeStep.php',
    ];
    $violations = namespaceReferenceViolations(
        sourcePath: $corePath,
        forbiddenNamespaces: ['Capell\\PublishingStudio'],
        excludedRelativePaths: $approvedFiles,
    );

    expect($violations)->toBeEmpty();
});

it('publishing-studio source only imports approved package surfaces', function (): void {
    $packagePath = dirname(__DIR__, 2);
    $forbiddenNamespaces = [
        'Capell\\Address',
        'Capell\\AIOrchestrator',
        'Capell\\Blog',
        'Capell\\FormBuilder',
        'Capell\\LayoutBuilder',
        'Capell\\MigrationAssistant\\Actions',
        'Capell\\MigrationAssistant\\Filament',
        'Capell\\MigrationAssistant\\Jobs',
        'Capell\\MigrationAssistant\\Services',
        'Capell\\Navigation',
        'Capell\\SeoSuite',
        'Capell\\Themes',
    ];
    $violations = namespaceReferenceViolations($packagePath . '/src', $forbiddenNamespaces);

    expect($violations)->toBeEmpty();
});

it('publishing-studio source uses strict equality', function (): void {
    $sourcePath = dirname(__DIR__, 2) . '/src';
    $violations = [];
    $files = (new Finder)
        ->files()
        ->in($sourcePath)
        ->name('*.php');

    foreach ($files as $file) {
        foreach (token_get_all($file->getContents()) as $token) {
            if (is_array($token) && in_array($token[0], [T_IS_EQUAL, T_IS_NOT_EQUAL], true)) {
                $violations[] = sprintf('%s:%d uses %s', $file->getRelativePathname(), $token[2], $token[1]);
            }
        }
    }

    expect($violations)->toBeEmpty();
});

/**
 * @param  list<string>  $forbiddenNamespaces
 * @param  list<string>  $excludedRelativePaths
 * @return list<string>
 */
function namespaceReferenceViolations(
    string $sourcePath,
    array $forbiddenNamespaces,
    array $excludedRelativePaths = [],
): array {
    $violations = [];
    $files = (new Finder)->files()->in($sourcePath)->name('*.php');

    foreach ($files as $file) {
        if (in_array($file->getRelativePathname(), $excludedRelativePaths, true)) {
            continue;
        }

        foreach ($forbiddenNamespaces as $namespace) {
            if (str_contains($file->getContents(), $namespace)) {
                $violations[] = sprintf('%s references %s', $file->getRelativePathname(), $namespace);
            }
        }
    }

    return $violations;
}
