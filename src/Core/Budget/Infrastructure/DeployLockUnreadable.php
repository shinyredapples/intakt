<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class DeployLockUnreadable extends RuntimeException implements ReportableFailure
{
    public static function at(string $lockFile, string $reason): self
    {
        return new self(sprintf('The deploy lock %s cannot be checked (%s), so nothing changed. Make its folder, under the install\'s share directory (APP_SHARE_DIR), a folder this user may write, then run this again.', $lockFile, $reason));
    }
}
