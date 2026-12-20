<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One read of a process's status line, made per scan, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployProcessStatus
{
    // Fields 3 to 22 of proc_pid_stat(5), whose positions the kernel keeps stable: state, group, session, the thread count (20) and the start time (22).
    private const string FIELDS = '/^(\S) -?\d+ (-?\d+) (-?\d+)(?: -?\d+){13} (\d+) -?\d+ (\d+)\b/';

    private function __construct(
        public int $pid,
        public string $state,
        public int $group,
        public int $session,
        private int $threads,
        public int $startedAt,
    ) {
    }

    // The command name may hold spaces and parentheses, so the fields are read after its last parenthesis.
    public static function parse(int $pid, string $line): ?self
    {
        $end = strrpos($line, ')');

        if (false === $end || 1 !== preg_match(self::FIELDS, substr($line, $end + 2), $fields)) {
            return null;
        }

        return new self($pid, $fields[1], (int) $fields[2], (int) $fields[3], (int) $fields[4], (int) $fields[5]);
    }

    // A process whose main thread ended with pthread_exit shows state Z while its other threads still run, so only a Z or X process left with one thread runs nothing and waits for its parent to reap it.
    public function isZombie(): bool
    {
        return in_array($this->state, ['Z', 'X'], true) && 1 === $this->threads;
    }
}
