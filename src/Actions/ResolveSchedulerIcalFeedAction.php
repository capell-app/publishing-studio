<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Data\SchedulerIcalFeedData;
use Capell\PublishingStudio\Models\SchedulerIcalToken;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

final class ResolveSchedulerIcalFeedAction
{
    use AsFake;
    use AsObject;

    public function handle(SchedulerIcalToken $token): SchedulerIcalFeedData
    {
        // Match the response's five-minute freshness window. Scope changes must never reuse a broader feed.
        $key = 'publishing-studio:scheduler-ical:v1:' . hash('sha256', implode('|', [
            $token->token_hash, $token->scope->value, (string) $token->site_id, $token->owner_type, (string) $token->owner_id,
        ]));
        $feed = Cache::remember($key, 300, static function () use ($token): SchedulerIcalFeedData {
            $body = BuildSchedulerIcalFeedAction::run($token);

            return new SchedulerIcalFeedData(
                body: $body,
                etag: hash('sha256', $body),
                lastModified: now()->toRfc7231String(),
            );
        });
        throw_unless($feed instanceof SchedulerIcalFeedData, RuntimeException::class, 'Invalid cached scheduler feed.');

        return $feed;
    }
}
