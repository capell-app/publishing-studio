<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Models;

use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\PublishingStudio\Support\WorkspaceSchema;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User;
use Override;

/**
 * A page or article somebody sent for review. It waits for anybody who may publish it, or went back with a note.
 *
 * @property int $id
 * @property int $site_id
 * @property string $record_type
 * @property int $record_id
 * @property int|null $page_draft_id the draft of a live page; the request ends when that is published or discarded
 * @property int|string|null $requested_by
 * @property CarbonImmutable $requested_at
 * @property int|string|null $sent_back_by
 * @property CarbonImmutable|null $sent_back_at
 * @property string|null $note
 * @property-read PageDraft|null $draft
 * @property-read (Model&Authenticatable)|null $requestedBy
 * @property-read (Model&Authenticatable)|null $sentBackBy
 */
final class ApprovalRequest extends Model
{
    use HasCapellTable;

    protected $table = 'publishing_approval_requests';

    protected $fillable = ['site_id', 'record_type', 'record_id', 'page_draft_id', 'requested_by', 'requested_at', 'sent_back_by', 'sent_back_at', 'note'];

    public static function of(Model $record): ?self
    {
        if (! self::isReady()) {
            return null;
        }

        return self::about($record)->first();
    }

    /** Whether the table is there. During an update pages are opened and saved before its migration has run. */
    public static function isReady(): bool
    {
        return WorkspaceSchema::hasTable((new self)->getTable());
    }

    /**
     * Ends the request about a page visitors did not see once it is published or gets a date. Taken off the site later, it
     * would wait again with an old name and an old note, and sending it would tell nobody.
     */
    public static function endOncePublished(Model $record): void
    {
        if (! $record->wasChanged(['visible_from', 'visible_until']) || PageReviewGuard::isStagedCopy($record)) {
            return;
        }

        // Going back in a page's history puts it live with model events off, so that is only noticed when it is taken off again.
        $before = clone $record;
        $before->setRawAttributes($record->getRawOriginal(), true);

        if ((self::isPublished($record) || self::isPublished($before)) && self::isReady()) {
            self::about($record)->whereNull('page_draft_id')->delete();
        }
    }

    /** The same when another copy of a page visitors did not see takes its place, and they see that one. */
    public static function endOnceReplaced(Model $page, Model $by): void
    {
        if (self::isPublished($by) && ! self::isPublished($page) && self::isReady()) {
            self::about($page)->whereNull('page_draft_id')->delete();
        }
    }

    /** The page is deleted for good. In the bin it keeps its request, which waits again when the page is restored. */
    public static function forget(Model $record): void
    {
        if (self::isReady()) {
            self::about($record)->delete();
        }
    }

    /** Whether it is still about something: a draft nobody published, or a page visitors do not see. */
    public function isOpenFor(Model $record): bool
    {
        if ($this->page_draft_id !== null) {
            return $this->draft instanceof PageDraft && $this->draft->goes_live_at === null;
        }

        return $record instanceof Publishable
            && in_array($record->publishVisibilityState(), [PublishVisibilityStateEnum::draft, PublishVisibilityStateEnum::expired], true);
    }

    public function wasSentBack(): bool
    {
        return $this->sent_back_at instanceof CarbonImmutable;
    }

    public function isFrom(?Authenticatable $person): bool
    {
        $id = $person?->getAuthIdentifier();

        return (is_int($id) || is_string($id)) && $this->requested_by !== null && (string) $this->requested_by === (string) $id;
    }

    /** @return BelongsTo<PageDraft, $this> */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(PageDraft::class, 'page_draft_id');
    }

    /** @return BelongsTo<Model, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo($this->userModel(), 'requested_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function sentBackBy(): BelongsTo
    {
        return $this->belongsTo($this->userModel(), 'sent_back_by');
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return ['requested_at' => 'immutable_datetime', 'sent_back_at' => 'immutable_datetime'];
    }

    /** @return Builder<self> */
    private static function about(Model $record): Builder
    {
        return self::query()->where('record_type', $record->getMorphClass())->where('record_id', $record->getKey());
    }

    private static function isPublished(Model $record): bool
    {
        // A copy that is brought back is still in the bin here. Its dates say what visitors are about to see.
        $copy = clone $record;
        $copy->setAttribute('deleted_at', null);

        return $copy instanceof Publishable
            && in_array($copy->publishVisibilityState(), [PublishVisibilityStateEnum::published, PublishVisibilityStateEnum::scheduled], true);
    }

    /** @return class-string<Model> */
    private function userModel(): string
    {
        $model = config('auth.providers.users.model');

        return is_string($model) && is_a($model, Model::class, true) ? $model : User::class;
    }
}
