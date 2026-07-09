<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Enums;

use Filament\Support\Contracts\HasLabel;

enum SchedulerSourceTypeEnum: string implements HasLabel
{
    case Page = 'page';
    case Workspace = 'workspace';

    public function getLabel(): string
    {
        return (string) __('capell-publishing-studio::scheduler.sources.' . $this->value);
    }
}
