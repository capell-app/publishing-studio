<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Checks;

use Capell\PublishingStudio\Models\Workspace;

class MissingAltTextCheck implements PublishCheck
{
    use ReadsPageText;

    public function identifier(): string
    {
        return 'missing-alt-text';
    }

    public function label(): string
    {
        return 'Missing Alt Text';
    }

    public function run(Workspace $workspace): PublishCheckResult
    {
        $messages = [];
        $entityRefs = [];

        foreach ($this->pageTexts($workspace) as $text) {
            $offendingCount = $this->countImagesWithoutAlt($text->html);

            if ($offendingCount > 0) {
                $messages[] = sprintf("Page '%s' has %d image(s) missing alt text.", $text->name, $offendingCount);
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

    private function countImagesWithoutAlt(string $html): int
    {
        if ($html === '') {
            return 0;
        }

        $count = 0;

        // Match <img ...> tags
        preg_match_all('/<img\b[^>]*>/i', $html, $imgMatches);

        foreach ($imgMatches[0] as $imgTag) {
            // Check if alt attribute is absent or empty
            if (! preg_match('/\balt\s*=\s*"[^"]+"/i', $imgTag) && ! preg_match('/\balt\s*=\s*\'[^\']+\'/i', $imgTag)) {
                $count++;
            }
        }

        return $count;
    }
}
