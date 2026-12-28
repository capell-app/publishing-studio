<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

use Capell\PublishingStudio\WorkspaceRegistry;

/**
 * What publishing a draft of one record type does to the live copy and to
 * everything that refers to it. Every type registered with
 * {@see WorkspaceRegistry} declares one.
 */
final readonly class RecordRule
{
    /**
     * @param  list<RecordReference>  $references
     * @param  list<string>  $copiedWithDraft
     * @param  list<string>  $jsonKeys
     */
    private function __construct(
        public bool $replacesLive,
        public array $references = [],
        public array $copiedWithDraft = [],
        public array $jsonKeys = [],
        public string $why = '',
        public bool $belongsToAnother = false,
        public bool $updatesLive = false,
        public ?string $nameColumn = null,
    ) {}

    /**
     * The published draft takes the live copy's place: links follow it, and
     * content the draft did not bring goes with it.
     *
     * @param  list<RecordReference>  $references  columns only this type is referred to by; {@see RecordReferences} holds the shared ones
     * @param  list<string>  $copiedWithDraft  content a draft starts with a full copy of, as `table.column`: a missing row was removed by
     *                                         the author, so it is not carried over
     * @param  list<string>  $jsonKeys  keys that hold this type's id, or a list of them, inside JSON columns
     * @param  bool  $belongsToAnother  part of another record, as words are part of a page: published and rolled back after every type that
     *                                  is not, because the record it belongs to first decides which of its parts stay
     */
    public static function replacesLive(array $references = [], array $copiedWithDraft = [], array $jsonKeys = [], bool $belongsToAnother = false): self
    {
        return new self(true, $references, $copiedWithDraft, $jsonKeys, belongsToAnother: $belongsToAnother);
    }

    /**
     * The live row keeps its id and gets what the draft says; the draft's row is removed. For a type that many records use
     * and that has no uuid, such as a layout.
     *
     * @param  string  $nameColumn  says which live row a draft belongs to when it was made before that was written down
     * @param  list<RecordReference>  $references  columns that can refer to the draft's row, and follow to the live one
     */
    public static function updatesLive(string $nameColumn, array $references = []): self
    {
        return new self(false, $references, updatesLive: true, nameColumn: $nameColumn);
    }

    /**
     * Nothing says which live row a draft of this type came from, so it goes
     * live beside that row. The old row stays live, so nothing loses its link.
     */
    public static function goesLiveBeside(string $why): self
    {
        return new self(false, why: $why);
    }
}
