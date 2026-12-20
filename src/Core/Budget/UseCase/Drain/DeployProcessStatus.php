<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One read of a process's status line, made per scan, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployProcessStatus
{
    // After the command name: the state, the parent, the group, the session, 15 fields and the start time in clock ticks since boot.
    private const string FIELDS = '/^(\S) -?\d+ (-?\d+) (-?\d+)(?: -?\d+){15} (\d+)\b/';

    private function __construct(
        public int $pid,
        public string $state,
        public int $group,
        public int $session,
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

        return new self($pid, $fields[1], (int) $fields[2], (int) $fields[3], (int) $fields[4]);
    }

    // A zombie (state Z or X) counts as ended because it holds no memory and runs nothing; only its parent has not reaped it.
    public function isZombie(): bool
    {
        return in_array($this->state, ['Z', 'X'], true);
    }
}
