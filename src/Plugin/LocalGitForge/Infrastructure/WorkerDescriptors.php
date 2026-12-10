<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Closure;
use RuntimeException;

// The descriptors a sandbox step must not inherit from the worker: proc_open() hands every inheritable one (an open file, a socket, a database handle) to the child as it is, and the sandbox's mounts and missing network do not take away what an open descriptor already reaches.
final readonly class WorkerDescriptors
{
    // Every descriptor the worker holds is listed here, so none is missed.
    private const string OPEN = '/proc/self/fd';

    private const int ERRORS = 2;

    private const array DEV_NULL = ['file', '/dev/null', 'r'];

    // Each descriptor the worker holds above standard error becomes the step's /dev/null, because a closed one cannot be asked for in a descriptor spec. A worker that cannot list them starts nothing, because the step would get them all.
    /**
     * @param array<int<0, max>, list<string>> $spec
     *
     * @return array<int<0, max>, list<string>>
     */
    public function closedIn(array $spec): array
    {
        $open = @scandir(self::OPEN);

        if (false === $open) {
            throw new RuntimeException('The worker\'s open descriptors could not be listed, so no sandbox step was started.');
        }

        foreach ($open as $entry) {
            if (ctype_digit($entry) && (int) $entry > self::ERRORS) {
                $spec[(int) $entry] = self::DEV_NULL;
            }
        }

        return $spec;
    }

    // The soft open-files limit raised to the hard one until the returned closure runs, because proc_open() opens one /dev/null in the worker for each closed descriptor until the fork, so a worker past half its soft limit could otherwise start no step.
    /**
     * @return Closure(): void
     */
    public function limitRaised(): Closure
    {
        $limits = posix_getrlimit();
        $soft = is_array($limits) ? $this->limitOf($limits['soft openfiles']) : 0;
        $hard = is_array($limits) ? $this->limitOf($limits['hard openfiles']) : 0;

        if ($soft === $hard || !posix_setrlimit(POSIX_RLIMIT_NOFILE, $hard, $hard)) {
            return static function (): void {};
        }

        return static function () use ($soft, $hard): void {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
        };
    }

    private function limitOf(int|string $limit): int
    {
        return 'unlimited' === $limit ? POSIX_RLIMIT_INFINITY : (int) $limit;
    }
}
