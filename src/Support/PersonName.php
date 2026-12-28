<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/** What to call a person in a message: the name on the account, or its number when it has none. */
final class PersonName
{
    public static function of(Authenticatable $person): string
    {
        $name = $person instanceof Model ? $person->getAttribute('name') : null;

        if (is_string($name) && trim($name) !== '') {
            return trim($name);
        }

        $identifier = $person->getAuthIdentifier();

        return '#' . (is_scalar($identifier) ? (string) $identifier : '');
    }
}
