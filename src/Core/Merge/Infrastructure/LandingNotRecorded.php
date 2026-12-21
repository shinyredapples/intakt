<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use RuntimeException;

final class LandingNotRecorded extends RuntimeException
{
    public static function of(LedgerEventKind $kind, string $reason): self
    {
        return new self(sprintf('The landing slot was left as it was, because its %s line was not stored: %s', $kind->value, $reason));
    }
}
