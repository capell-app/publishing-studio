<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Actions;

use Capell\PublishingStudio\Models\Workspace;
use Capell\PublishingStudio\Support\PersonName;
use Capell\PublishingStudio\Support\WorkspaceApprovers;
use Illuminate\Contracts\Auth\Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Says what a workspace in review still needs, and from whom.
 *
 * @method static string run(Workspace $workspace, ?Authenticatable $reader = null)
 */
final class DescribeWorkspaceSignOffsAction
{
    use AsFake;
    use AsObject;

    private const int NAMES_SHOWN = 3;

    public function handle(Workspace $workspace, ?Authenticatable $reader = null): string
    {
        $missing = $workspace->requiredApprovalLevels() - $workspace->currentRoundApprovals()->count();

        if ($missing <= 0) {
            return (string) __('capell-publishing-studio::workspace.approval.complete');
        }

        $people = WorkspaceApprovers::next($workspace);

        if ($people->isEmpty()) {
            return trans_choice('capell-publishing-studio::workspace.approval.nobody_left', $missing, ['count' => $missing]);
        }

        $isReader = static fn (Authenticatable $person): bool => WorkspaceApprovers::isAmong($reader, [$person]);
        $isOwnWork = $reader instanceof Authenticatable && WorkspaceApprovers::isAuthor($reader, $workspace);

        if ($isOwnWork && WorkspaceApprovers::isAmong($reader, $people)) {
            return (string) __('capell-publishing-studio::workspace.approval.author_may');
        }

        $needed = trans_choice('capell-publishing-studio::workspace.approval.needed', $missing, [
            'count' => $missing,
            'people' => $this->names(array_values($people
                ->map(static fn (Authenticatable $person): string => $isReader($person)
                    ? (string) __('capell-publishing-studio::workspace.approval.you')
                    : PersonName::of($person))
                ->all())),
        ]);

        return $isOwnWork
            ? $needed . ' ' . __('capell-publishing-studio::workspace.approval.author_waits')
            : $needed;
    }

    /** @param  list<string>  $names */
    private function names(array $names): string
    {
        $unnamed = count($names) - self::NAMES_SHOWN;

        if ($unnamed > 0) {
            return trans_choice('capell-publishing-studio::workspace.approval.people_and_more', $unnamed, [
                'people' => implode(', ', array_slice($names, 0, self::NAMES_SHOWN)),
                'count' => $unnamed,
            ]);
        }

        if (count($names) < 2) {
            return implode('', $names);
        }

        $last = array_pop($names);

        return (string) __('capell-publishing-studio::workspace.approval.people_or', [
            'people' => implode(', ', $names),
            'last' => $last,
        ]);
    }
}
