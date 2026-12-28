<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Data\SchedulerIcalFeedData;
use Capell\PublishingStudio\Models\SchedulerIcalToken;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ResolveSchedulerIcalFeedAction
{
    use AsFake;
    use AsObject;

    public function handle(SchedulerIcalToken $token): SchedulerIcalFeedData
    {
        // Match the response's five-minute freshness window. Scope changes must never reuse a broader feed.
        $key = 'publishing-studio:scheduler-ical:v2:' . hash('sha256', implode('|', [
            $token->token_hash, $token->scope->value, (string) $token->site_id, $token->owner_type, (string) $token->owner_id,
        ]));
        // Plain strings, not the feed itself: Laravel's default cache setting cannot read an object back.
        /** @var array{body: string, etag: string, lastModified: string} $feed */
        $feed = Cache::remember($key, 300, static function () use ($token): array {
            $body = BuildSchedulerIcalFeedAction::run($token);

            return [
                'body' => $body,
                'etag' => hash('sha256', $body),
                'lastModified' => now()->toRfc7231String(),
            ];
        });

        return new SchedulerIcalFeedData($feed['body'], $feed['etag'], $feed['lastModified']);
    }
}
