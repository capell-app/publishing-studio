<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Data;

use Spatie\LaravelData\Data;

/** One reason a workspace cannot go live, with the pages it is about. */
final class PublishBlockerData extends Data
{
    /** @param  list<array{name: string, url: string|null}>  $pages */
    public function __construct(
        public string $message,
        public array $pages = [],
    ) {}
}
