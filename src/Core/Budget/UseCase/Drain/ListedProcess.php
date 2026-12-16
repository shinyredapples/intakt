<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One read of a process's status line in /proc, made per scan, so the container has no reason to hold it.
#[Exclude]
final readonly class ListedProcess
{
    private function __construct(
        public int $pid,
        public int $group,
        public int $startedAt,
        private string $state,
    ) {
    }

    // The command name may hold spaces and parentheses, so the fields are read after its last parenthesis.
    public static function read(int $pid): ?self
    {
        $stat = @file_get_contents(sprintf('/proc/%d/stat', $pid));

        if (false === $stat || false === ($end = strrpos($stat, ')'))) {
            return null;
        }

        $fields = explode(' ', substr($stat, $end + 2));

        return new self($pid, (int) ($fields[2] ?? 0), (int) ($fields[19] ?? 0), $fields[0]);
    }

    public function isZombie(): bool
    {
        return 'Z' === $this->state;
    }

    public function hasEndedSince(): bool
    {
        $now = self::read($this->pid);

        return !$now instanceof self || $now->isZombie();
    }

    public function environment(): string|false
    {
        return @file_get_contents(sprintf('/proc/%d/environ', $this->pid));
    }

    // Null once the process is gone; an unreadable Uid line cannot rule this user out, so it counts as holding one of its ids.
    public function holdsOneOfTheseUserIds(int ...$users): ?bool
    {
        $status = @file_get_contents(sprintf('/proc/%d/status', $this->pid));

        if (false === $status) {
            return is_dir(sprintf('/proc/%d', $this->pid)) ? true : null;
        }

        if (1 !== preg_match('/^Uid:\s+(\d+)\s+(\d+)\s+(\d+)/m', $status, $ids)) {
            return true;
        }

        return [] !== array_intersect([(int) $ids[1], (int) $ids[2], (int) $ids[3]], $users);
    }
}
