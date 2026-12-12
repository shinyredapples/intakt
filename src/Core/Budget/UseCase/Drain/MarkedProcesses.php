<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The processes of one deploy command: its process group and every process that kept the mark in its environment. Read from /proc, because a process that left the group is found only by that mark; one that both leaves the session and clears its environment cannot be found (a known limit, decided in #4717).
#[Exclude]
final readonly class MarkedProcesses
{
    public const string MARK = 'INTAKT_DEPLOY_MARK';

    public const string TABLE = '/proc';

    // A null group stands for a command that ended before its pid was read, so it is found by the mark alone; 0 and 1 must never reach posix_kill(), which would signal this process's own group or every process it may signal.
    public function __construct(
        private ?int $group,
        private string $mark,
        private string $table = self::TABLE,
    ) {
    }

    /**
     * @throws ProcessesUnreadable
     */
    public function signal(int $signal): void
    {
        if (null !== $this->group && 1 < $this->group) {
            posix_kill(-$this->group, $signal);
        }

        foreach ($this->remaining() as $pid) {
            posix_kill($pid, $signal);
        }
    }

    /**
     * @return list<int>
     *
     * @throws ProcessesUnreadable
     */
    public function remaining(): array
    {
        $entries = @scandir($this->table);
        if (false === $entries) {
            throw ProcessesUnreadable::in($this->table);
        }

        $remaining = [];
        foreach ($entries as $entry) {
            if (1 === preg_match('/^[1-9][0-9]*$/', $entry) && getmypid() !== (int) $entry && $this->tracks($this->table.'/'.$entry)) {
                $remaining[] = (int) $entry;
            }
        }

        return $remaining;
    }

    // A zombie is left out, because it has ended and waits only for whoever reaps it.
    private function tracks(string $folder): bool
    {
        $stat = @file_get_contents($folder.'/stat');

        if (false === $stat) {
            return false;
        }

        // After the last parenthesis, because the command name inside them may hold spaces and parentheses.
        [$state, , $processGroup] = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));

        return !in_array($state, ['Z', 'X'], true) && ((int) $processGroup === $this->group || $this->carriesTheMark($folder));
    }

    private function carriesTheMark(string $folder): bool
    {
        $environment = @file_get_contents($folder.'/environ');

        return false !== $environment && in_array(self::MARK.'='.$this->mark, explode("\0", $environment), true);
    }
}
