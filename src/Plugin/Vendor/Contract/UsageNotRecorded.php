<?php

declare(strict_types=1);

namespace Intakt\Plugin\Vendor\Contract;

use Intakt\Core\Ledger\Contract\AppendResult;
use RuntimeException;
use Throwable;

final class UsageNotRecorded extends RuntimeException
{
    private readonly bool $lockedOut;

    public function __construct(string $usage, AppendResult $refused, ?Throwable $previous = null)
    {
        parent::__construct(sprintf('Token usage was not recorded (%s): %s', $refused->failure, $usage), previous: $previous);
        $this->lockedOut = $refused->wasLockedOut();
    }

    // Told apart, because a lock passes and a refused row of another cause does not.
    public function wasLockedOut(): bool
    {
        return $this->lockedOut;
    }
}
