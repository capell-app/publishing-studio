<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\References;

/** What happens to a row that refers to a record when another copy of that record goes live. */
enum ReferenceKind: string
{
    /** Something else points at the record, such as a menu item: it always points at the live copy. */
    case Link = 'link';

    /** Part of the record, such as its tags: it goes with the record unless the copy brought its own. */
    case Content = 'content';

    /** Ids kept inside a JSON column. They follow the live copy, as links do. */
    case Json = 'json';

    /** A note about one copy, such as an audit entry: it stays with the copy it was written about. */
    case Stays = 'stays';
}
