<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Checks;

use Capell\PublishingStudio\Models\Workspace;

class AccessibilityCheck implements PublishCheck
{
    use ReadsPageText;

    public function identifier(): string
    {
        return 'accessibility';
    }

    public function label(): string
    {
        return 'Accessibility';
    }

    public function run(Workspace $workspace): PublishCheckResult
    {
        $messages = [];
        $entityRefs = [];

        foreach ($this->pageTexts($workspace) as $text) {
            $pageIssues = $this->detectIssues($text->html);

            if ($pageIssues !== []) {
                foreach ($pageIssues as $issue) {
                    $messages[] = sprintf("Page '%s': %s", $text->name, $issue);
                }

                $entityRefs[] = $text->reference;
            }
        }

        if ($messages === []) {
            return new PublishCheckResult(
                identifier: $this->identifier(),
                label: $this->label(),
                severity: PublishCheckSeverity::Info,
            );
        }

        return new PublishCheckResult(
            identifier: $this->identifier(),
            label: $this->label(),
            severity: PublishCheckSeverity::Warn,
            messages: $messages,
            entityRefs: $entityRefs,
        );
    }

    /** @return list<string> */
    private function detectIssues(string $html): array
    {
        if ($html === '') {
            return [];
        }

        $issues = [];

        // Detect empty anchor tags (no text content)
        preg_match_all('/<a\b[^>]*>([\s]*)<\/a>/i', $html, $anchorMatches);
        $emptyAnchorCount = count($anchorMatches[0]);

        if ($emptyAnchorCount > 0) {
            $issues[] = sprintf('Found %d anchor(s) with no text content.', $emptyAnchorCount);
        }

        // Detect images used as links without alt text: <a ...><img ...></a>
        // where the img has no meaningful alt attribute
        preg_match_all('/<a\b[^>]*>\s*(<img\b[^>]*>)\s*<\/a>/i', $html, $linkedImgMatches);

        $missingAltLinkCount = 0;
        foreach ($linkedImgMatches[1] as $imgTag) {
            if (! preg_match('/\balt\s*=\s*"[^"]+"/i', $imgTag) && ! preg_match('/\balt\s*=\s*\'[^\']+\'/i', $imgTag)) {
                $missingAltLinkCount++;
            }
        }

        if ($missingAltLinkCount > 0) {
            $issues[] = sprintf('Found %d image(s) used as links without alt text.', $missingAltLinkCount);
        }

        return $issues;
    }
}
