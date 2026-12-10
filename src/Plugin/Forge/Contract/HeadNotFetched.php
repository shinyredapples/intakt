<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use RuntimeException;
use Throwable;

// A cause chained as previous, never thrown alone, so callers keep catching ForgeReadFailed; the watcher reads it as a wait for the head, because a head the forge listed reaches the clone once a fetch brings it.
final class HeadNotFetched extends RuntimeException
{
    public function __construct(CommitId $head, ?Throwable $fetchFailure = null)
    {
        parent::__construct(sprintf('The head %s is not in the local repository yet.', $head->hash), 0, $fetchFailure);
    }

    // Along the whole chain, because the query bus wraps a handler's failure in its own exception.
    public static function isCauseOf(Throwable $failure): bool
    {
        for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return true;
            }
        }

        return false;
    }
}
