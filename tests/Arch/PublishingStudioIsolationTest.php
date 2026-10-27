<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('core only references publishing studio through its approved public seams', function (): void {
    // The installed Core is the one attested: a sibling checkout or an environment-selected root could be another revision.
    $corePath = dirname(__DIR__, 4) . '/vendor/capell-app/core/src';

    if (! is_dir($corePath)) {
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
