<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

// Holds the zombie rule in one place, so every reader of a stat line agrees on it; field numbers follow proc_pid_stat(5).
final readonly class DeployProcessStatus
{
    private const int NO_SESSION = -1;

    // The command name in parentheses may hold spaces and parentheses itself, so the greedy match ends at the line's last ")". The start time (field 22) is optional, because only a process outside the group needs it to be told apart from one that took its pid later.
    private const string STAT = '/^\d+ \(.*\) (\S) -?\d+ (-?\d+) (-?\d+) (?:-?\d+ ){13}(\d+)(?: -?\d+ (\d+))?(?:\s|$)/s';

    private function __construct(
        public int $group,
        public int $session,
        public ?int $start,
        private string $state,
        private int $threads,
    ) {
    }

    public static function ofStatLine(string $line): ?self
    {
        if (1 !== preg_match(self::STAT, $line, $fields)) {
            return null;
        }

        return new self((int) $fields[2], (int) $fields[3], isset($fields[5]) ? (int) $fields[5] : null, $fields[1], (int) $fields[4]);
    }

    // The session is compared too, because a start time counts clock ticks, so a later process can share it, and a process can leave the session with setsid() and keep it. The group is not, because a process may still move between the session's groups.
    public function isTheSameProcessAs(self $found): bool
    {
        return null !== $this->start && $found->start === $this->start && $found->session === $this->session;
    }

    // Linux shows session -1 for a process its parent is reaping during the read, so the line names neither the session it was in nor a process that still runs.
    public function isBeingReaped(): bool
    {
        return self::NO_SESSION === $this->session;
    }

    // State Z or X also shows a process whose main thread exited with pthread_exit while other threads still run, so only one with no thread left but that one runs nothing and holds no memory.
    public function isZombie(): bool
    {
        return in_array($this->state, ['Z', 'X'], true) && 1 === $this->threads;
    }
}
