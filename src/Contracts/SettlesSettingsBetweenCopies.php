<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Lets a package decide what becomes of one of its settings when a draft or an earlier release goes live in place of
 * another copy, instead of the incoming copy's setting always winning.
 *
 * Changing such a setting on the live record is not a conflict for open drafts, because nothing is lost.
 *
 * Tag an implementation with {@see self::TAG}.
 */
interface SettlesSettingsBetweenCopies
{
    public const string TAG = 'capell.publishing-studio.settles-settings-between-copies';

    /** The top-level key in the record's `meta` that this package looks after. */
    public function settingsKey(): string;

    /**
     * What the incoming copy keeps under the key. Null leaves the key out. Runs inside the transaction that switches the
     * copies, and must save neither of them.
     */
    public function settle(Model $incoming, Model $outgoing, bool $isRestore): mixed;
}
