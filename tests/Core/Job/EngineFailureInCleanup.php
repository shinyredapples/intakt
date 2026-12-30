<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Closure;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use LogicException;
use Throwable;

final readonly class EngineFailureInCleanup
{
    // Thrown out of a real finally, because PHP itself links the failure it replaces as the previous one there, and the constructor takes none.
    public static function replacing(Throwable $first, DockerEngineFailed $refusedRemoval): DockerEngineFailed
    {
        try {
            self::runThenCleanUp(static fn () => throw $first, static fn () => throw $refusedRemoval);
        } catch (DockerEngineFailed $failed) {
            return $failed;
        }

        throw new LogicException('The cleanup did not fail.');
    }

    /**
     * @param Closure(): mixed $run
     * @param Closure(): mixed $cleanUp
     */
    private static function runThenCleanUp(Closure $run, Closure $cleanUp): void
    {
        try {
            $run();
        } finally {
            $cleanUp();
        }
    }
}
