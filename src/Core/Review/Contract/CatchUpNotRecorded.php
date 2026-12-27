<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use RuntimeException;
use Throwable;

final class CatchUpNotRecorded extends RuntimeException
{
    public static function of(string $change, Throwable $refused): self
    {
        return new self(sprintf('The landing of %s was left open, because its due catch-up review was not stored: %s', $change, $refused->getMessage()), 0, $refused);
    }
}
