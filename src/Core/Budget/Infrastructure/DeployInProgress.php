<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class DeployInProgress extends RuntimeException implements ReportableFailure
{
    public static function at(string $lockFile): self
    {
        return new self(sprintf('The deploy lock is busy: another process holds %s (a running deploy, or a drain or undrain in progress). Nothing was changed, and a running deploy keeps its drain; run this again once the lock is free.', $lockFile));
    }

    public static function forAnotherDeploy(string $lockFile): self
    {
        return new self(sprintf('Another deploy is running: another process held the deploy lock %s for the whole wait. This deploy did not start; run it again once that deploy has ended or was stopped.', $lockFile));
    }
}
