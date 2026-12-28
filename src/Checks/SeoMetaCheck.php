<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Checks;

use Capell\PublishingStudio\Models\Workspace;

class SeoMetaCheck implements PublishCheck
{
    private const string SEO_CHECK_MODE_BLOCKER = 'blocker';

    private const string SEO_CHECK_MODE_IGNORED = 'ignored';

    private const string SEO_CHECK_MODE_WARNING = 'warning';

    public function identifier(): string
    {
        return 'seo-meta';
    }

    public function label(): string
    {
        return 'SEO Meta';
    }

    public function run(Workspace $workspace): PublishCheckResult
    {
        // Without SEO Suite nothing says which titles and descriptions a page needs.
        return $this->runSeoSuiteProvider($workspace) ?? new PublishCheckResult(
            identifier: $this->identifier(),
            label: $this->label(),
            severity: PublishCheckSeverity::Info,
        );
    }

    private function runSeoSuiteProvider(Workspace $workspace): ?PublishCheckResult
    {
        if (! app()->bound($this->seoPublishReportProviderContract())) {
            return null;
        }

        $provider = app()->make($this->seoPublishReportProviderContract());

        if (! is_object($provider) || ! method_exists($provider, 'forWorkspace')) {
            return null;
        }

        $report = $provider->forWorkspace($workspace);
        $messages = [];
        $entityRefs = [];
        $blocking = [];
        $hasWarningIssue = false;

        foreach ($report as $pageReport) {
            if (! is_array($pageReport)) {
                continue;
            }

            $pageLabel = $this->pageLabel($pageReport['page'] ?? null);
            $issues = $pageReport['issues'] ?? [];

            if (! is_array($issues)) {
                continue;
            }

            foreach ($issues as $issue) {
                if (! is_array($issue)) {
                    continue;
                }

                $severity = $this->issueSeverity($issue['severity'] ?? null);
                $mode = $this->publishGateMode($issue['key'] ?? null, $severity);

                if ($mode === self::SEO_CHECK_MODE_IGNORED) {
                    continue;
                }

                if ($mode === self::SEO_CHECK_MODE_BLOCKER) {
                    $blocking[] = count($messages);
                } elseif ($mode === self::SEO_CHECK_MODE_WARNING) {
                    $hasWarningIssue = true;
                }

                $message = is_string($issue['message'] ?? null)
                    ? trim($issue['message'])
                    : 'SEO issue detected.';

                $messages[] = sprintf("Page '%s': %s", $pageLabel, $message !== '' ? $message : 'SEO issue detected.');
                $entityRefs[] = $this->pageReference($pageReport['page'] ?? null);
            }
        }

        $severity = match (true) {
            $blocking !== [] => PublishCheckSeverity::Error,
            $hasWarningIssue => PublishCheckSeverity::Warn,
            default => PublishCheckSeverity::Info,
        };

        return new PublishCheckResult(
            identifier: $this->identifier(),
            label: $this->label(),
            severity: $severity,
            messages: $messages,
            entityRefs: $entityRefs,
            blocking: $blocking,
        );
    }

    /** @return array{model: string, uuid?: string} */
    private function pageReference(mixed $page): array
    {
        $uuid = is_array($page) ? $page['uuid'] ?? null : null;

        return is_string($uuid) && $uuid !== '' ? ['model' => 'Page', 'uuid' => $uuid] : ['model' => 'Page'];
    }

    private function pageLabel(mixed $page): string
    {
        if (! is_array($page)) {
            return 'unknown';
        }

        foreach (['label', 'slug', 'uuid', 'id'] as $key) {
            if (! array_key_exists($key, $page)) {
                continue;
            }

            if (! is_scalar($page[$key])) {
                continue;
            }

            $value = trim((string) $page[$key]);

            if ($value !== '') {
                return $value;
            }
        }

        return 'unknown';
    }

    private function issueSeverity(mixed $severity): ?string
    {
        if (is_object($severity) && property_exists($severity, 'value') && is_scalar($severity->value)) {
            return strtolower((string) $severity->value);
        }

        if (! is_scalar($severity)) {
            return null;
        }

        return strtolower((string) $severity);
    }

    private function publishGateMode(mixed $key, ?string $severity): string
    {
        $keyValue = is_scalar($key) ? trim((string) $key) : null;
        $configuredMode = $keyValue === null || $keyValue === ''
            ? null
            : config(sprintf('capell-seo-suite.publish_gates.checks.%s', $keyValue));

        if (is_string($configuredMode)) {
            $normalizedMode = $this->normalizeConfiguredMode($configuredMode);

            if ($normalizedMode !== null) {
                return $normalizedMode;
            }
        }

        return $this->defaultModeForSeverity($severity);
    }

    private function defaultModeForSeverity(?string $severity): string
    {
        return $severity === 'critical'
            ? self::SEO_CHECK_MODE_BLOCKER
            : self::SEO_CHECK_MODE_WARNING;
    }

    private function normalizeConfiguredMode(string $configuredMode): ?string
    {
        return match ($configuredMode) {
            self::SEO_CHECK_MODE_BLOCKER => self::SEO_CHECK_MODE_BLOCKER,
            self::SEO_CHECK_MODE_IGNORED => self::SEO_CHECK_MODE_IGNORED,
            self::SEO_CHECK_MODE_WARNING => self::SEO_CHECK_MODE_WARNING,
            default => null,
        };
    }

    private function seoPublishReportProviderContract(): string
    {
        return implode('\\', [
            'Capell',
            'SeoSuite',
            'Contracts',
            'SeoPublishReportProvider',
        ]);
    }
}
