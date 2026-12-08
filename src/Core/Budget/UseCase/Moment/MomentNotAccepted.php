<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Moment;

use Intakt\Core\Platform\Contract\ReportableFailure;
use InvalidArgumentException;

final class MomentNotAccepted extends InvalidArgumentException implements ReportableFailure
{
    public static function unreadable(string $text): self
    {
        return new self(sprintf('"%s" is not a moment; write it as 2026-12-24T18:00 (UTC).', $text));
    }

    public static function notAhead(): self
    {
        return new self('The moment must lie ahead.');
    }
}
