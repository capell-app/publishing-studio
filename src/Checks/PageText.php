<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Checks;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;

/** What visitors will read on one planned page in one language. */
final readonly class PageText
{
    /**
     * @param  string  $name  the page, with the language when the workspace holds the page in several
     * @param  array{model: string, uuid: string}  $reference
     */
    public function __construct(
        public string $name,
        public array $reference,
        public Site $site,
        public ?Language $language,
        public string $html,
    ) {}
}
