<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Throwable;

final class CatchUpRunNotRequested extends RuntimeException implements ReportableFailure
{
    public static function because(Throwable $refused): self
    {
        return new self('The run was not asked for, and the catch-up review stays with the Maintainer: '.$refused->getMessage(), 0, $refused);
    }
}
