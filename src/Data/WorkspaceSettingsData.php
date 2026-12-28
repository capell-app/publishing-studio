<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Data;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class WorkspaceSettingsData extends Data
{
    /** One person can run a site, so a workspace needs one sign-off unless somebody asks for more. */
    public const int DEFAULT_APPROVAL_LEVELS = 1;

    public function __construct(
        public int $requiredApprovalLevels = self::DEFAULT_APPROVAL_LEVELS,
    ) {}
}
