<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use RuntimeException;
use Throwable;

// A cause chained as previous, never thrown alone, so callers keep catching ForgeReadFailed; the size screening reads it as a change past every limit, with the commit its record names as the base.
final class ChangeTooLargeToRead extends RuntimeException
{
    public function __construct(public readonly CommitId $base, int $mostBytes)
    {
        parent::__construct(sprintf('Reading the change takes more than %d bytes.', $mostBytes));
    }

    // Along the whole chain, because the query bus wraps a handler's failure in its own exception.
    public static function causeOf(Throwable $failure): ?self
    {
        for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return $cause;
            }
        }

        return null;
    }
}
