<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use RuntimeException;

// The descriptors a sandbox step must not inherit from the worker: proc_open() hands every inheritable one (an open file, a socket, a database handle) to the child as it is, and the sandbox's mounts and missing network do not take away what an open descriptor already reaches.
final readonly class WorkerDescriptors
{
    // Every descriptor the worker holds is listed here, so none is missed.
    private const string OPEN = '/proc/self/fd';

    // By its absolute path, because the step starts in the commit's export, where a lookup through an empty or relative PATH entry could find the commit's own file named bash; Debian's essential bash is always there.
    private const string BASH = '/bin/bash';

    // The child closes every descriptor above standard error before it runs the step, instead of a descriptor spec that names each one: proc_open() dup()s a descriptor in the worker for every spec entry until the fork, so a worker using more than half of an open-files limit it cannot raise could start no step. bash, because dash reads a redirection's number only up to 9; it lists its own descriptors with the glob, and a name that is not a number means the list could not be read, so nothing runs. exec keeps the step's first process, so killing it still ends the sandbox's PID namespace.
    private const array CLOSE_ABOVE_ERRORS = [self::BASH, '-c', <<<'SH'
        for fd in /proc/self/fd/*; do
            n=${fd##*/}
            case $n in ''|*[!0-9]*) printf '%s\n' "the step's open descriptors could not be listed, so it was not started." >&2; exit 126 ;; esac
            if [ "$n" -gt 2 ]; then eval "exec $n>&-"; fi
        done
        exec "$@"
        SH, 'bash'];

    // A worker that cannot list its descriptors, or has no bash to close them, starts nothing, because the step would get them all.
    /**
     * @param list<string> $command
     *
     * @return list<string>
     */
    public function closedBefore(array $command): array
    {
        if (false === @scandir(self::OPEN)) {
            throw new RuntimeException('The worker\'s open descriptors could not be listed, so no sandbox step was started.');
        }

        if (!is_file(self::BASH) || !is_executable(self::BASH)) {
            throw new RuntimeException(sprintf('%s, which closes the worker\'s descriptors before a sandbox step, is missing, so no step was started.', self::BASH));
        }

        return [...self::CLOSE_ABOVE_ERRORS, ...$command];
    }
}
