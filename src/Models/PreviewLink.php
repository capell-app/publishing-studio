<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Models;

use Capell\Core\Concerns\HasCapellTable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;
use Override;

/**
 * Persistent record of a signed preview URL that has been issued for a
 * workspace. The token is the authoritative validity key — signed URLs stay
 * tamper-resistant but revocation is enforced against this row, not the URL
 * signature TTL.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $token
 * @property string $token_hash
 * @property string|null $issued_by_type
 * @property int|null $issued_by_id
 * @property CarbonImmutable $issued_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $last_accessed_at
 * @property int $access_count
 * @property-read Workspace $workspace
 */
class PreviewLink extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'workspace_id',
        'token',
        'token_hash',
        'issued_by_type',
        'issued_by_id',
        'issued_at',
        'expires_at',
        'revoked_at',
        'last_accessed_at',
        'access_count',
    ];

    /**
     * An edit page sends every column that is not named here to the browser.
     *
     * @var list<string>
     */
    protected $hidden = ['token'];

    public static function generateToken(): string
    {
        return Str::lower(Str::random(48));
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function issuedBy(): MorphTo
    {
        return $this->morphTo();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        return $this->expires_at->lessThanOrEqualTo($now ?? CarbonImmutable::now());
    }

    public function isUsable(?CarbonImmutable $now = null): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired($now);
    }

    #[Override]
    protected static function booted(): void
    {
        static::saving(function (self $previewLink): void {
            if ($previewLink->isDirty('token') && is_string($previewLink->token) && $previewLink->token !== '') {
                $previewLink->token_hash = hash('sha256', $previewLink->token);
            }
        });
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'issued_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'last_accessed_at' => 'immutable_datetime',
            'access_count' => 'integer',
            'token' => 'encrypted',
        ];
    }
}
