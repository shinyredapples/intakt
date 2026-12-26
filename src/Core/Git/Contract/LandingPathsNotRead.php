<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Throwable;

final class LandingPathsNotRead extends RuntimeException implements ReportableFailure
{
    public static function of(BranchMerge $landing, Throwable $unreadable): self
    {
        return new self(sprintf('The paths %s changed on main could not be read: %s', $landing->head, $unreadable->getMessage()), 0, $unreadable);
    }
}
