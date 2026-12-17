<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Throwable;

final class ReviewImageClisUnknown extends RuntimeException implements ReportableFailure
{
    public static function because(Throwable $previous): self
    {
        return new self('The CLIs of the review image are unknown: '.$previous->getMessage(), previous: $previous);
    }
}
