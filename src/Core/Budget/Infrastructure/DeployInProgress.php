<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class DeployInProgress extends RuntimeException implements ReportableFailure
{
    public static function at(string $lockFile): self
    {
        return new self(sprintf('A deploy is running: another process holds the deploy lock %s. Its drain stays in place; run this again once that deploy has ended or was stopped.', $lockFile));
    }

    public static function forAnotherDeploy(string $lockFile): self
    {
        return new self(sprintf('Another deploy is running: another process held the deploy lock %s for the whole two-second wait. This deploy did not start; run it again once that deploy has ended or was stopped.', $lockFile));
    }
}
