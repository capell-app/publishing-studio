<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

/** What a copy of a record had when it left live, as the release that replaced it wrote down. Row keys are by reference name. */
final readonly class CopyContent
{
    /**
     * @param  array<string, list<int>>  $had  the copy's own rows
     * @param  array<string, list<int>>  $elsewhere  rows that other copies and drafts of the record had then
     * @param  array<string, list<int>>  $brought  rows that came with a draft of the record, in any release
     */
    public function __construct(public array $had, private array $elsewhere, private array $brought) {}

    /** @return list<int> rows that belong to a release; any other was added on the live site since */
    public function knownFor(RecordReference $reference): array
    {
        $name = $reference->name();

        return array_values(array_unique([...$this->had[$name] ?? [], ...$this->elsewhere[$name] ?? [], ...$this->brought[$name] ?? []]));
    }
}
