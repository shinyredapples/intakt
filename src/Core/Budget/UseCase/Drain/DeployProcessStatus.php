<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

// The fields of a /proc/<pid>/stat line the deploy cleanup reads: the state (field 3), the process group (field 5) and num_threads (field 20, proc_pid_stat(5)).
final readonly class DeployProcessStatus
{
    // The command name in parentheses may hold spaces and parentheses itself, so the greedy match ends at the line's last ")".
    private const string STAT = '/^\d+ \(.*\) (\S) -?\d+ (-?\d+) (?:-?\d+ ){14}(\d+)(?:\s|$)/s';

    private function __construct(
        public int $group,
        private string $state,
        private int $threads,
    ) {
    }

    public static function ofStatLine(string $line): ?self
    {
        if (1 !== preg_match(self::STAT, $line, $fields)) {
            return null;
        }

        return new self((int) $fields[2], $fields[1], (int) $fields[3]);
    }

    // State Z or X also shows a process whose main thread exited with pthread_exit while other threads still run, so only one with no thread left but that one runs nothing and holds no memory.
    public function isZombie(): bool
    {
        return in_array($this->state, ['Z', 'X'], true) && 1 === $this->threads;
    }
}
