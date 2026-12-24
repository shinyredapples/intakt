<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMainHead;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Throwable;

final class MainNotChecked extends RuntimeException implements ReportableFailure
{
    public static function in(string $repository, string $reason, ?Throwable $previous = null): self
    {
        return new self(sprintf('main\'s head could not be checked in "%s": %s', $repository, $reason), previous: $previous);
    }
}
