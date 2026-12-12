<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Process\Process;

// The processes of one deploy command: its process group and every process that kept the mark in its environment. Read from /proc, because a process that left the group is found only by that mark; one that both leaves the session and clears its environment cannot be found (a known limit, decided in #4717).
#[Exclude]
final readonly class MarkedProcesses
{
    public const string MARK = 'INTAKT_DEPLOY_MARK';

    public const string TABLE = '/proc';

    // Run by the session leader setsid starts: it writes its own pid, which is the group id, then becomes the command, so the group is on record before the command can exit. Plain exec, because env would read a first word such as RELEASE=production as an assignment, print the environment and run nothing.
    private const string WRITE_THE_GROUP_THEN_EXEC = 'printf "%s" "$$" > "$1" && shift && exec "$@"';

    public function __construct(
        private string $groupFile,
        private string $mark,
        private string $table = self::TABLE,
    ) {
    }

    // "--" after setsid, so a word of the command is never read as one of its options. No time limit of the process's own, because DeployProcesses ends it at the deadline together with every process it started.
    /**
     * @param non-empty-list<string> $command
     */
    public function session(array $command): Process
    {
        return new Process(['setsid', '--', 'sh', '-c', self::WRITE_THE_GROUP_THEN_EXEC, 'intakt-deploy', $this->groupFile, ...$command], null, [self::MARK => $this->mark], null, null);
    }

    /**
     * @throws ProcessesUnreadable
     */
    public function signal(int $signal): void
    {
        $group = $this->group();
        // Never 0 or 1, which posix_kill() would read as this process's own group or as every process it may signal.
        if (null !== $group && 1 < $group) {
            posix_kill(-$group, $signal);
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

        $group = $this->group();
        $remaining = [];
        foreach ($entries as $entry) {
            if (1 === preg_match('/^[1-9][0-9]*$/', $entry) && getmypid() !== (int) $entry && $this->tracks($this->table.'/'.$entry, $group)) {
                $remaining[] = (int) $entry;
            }
        }

        return $remaining;
    }

    // Null until the session leader has written it, so a command found before then is found by the mark alone.
    private function group(): ?int
    {
        $written = trim((string) @file_get_contents($this->groupFile));

        return 1 === preg_match('/^[1-9][0-9]*$/', $written) ? (int) $written : null;
    }

    // A zombie is left out, because it has ended and waits only for whoever reaps it.
    private function tracks(string $folder, ?int $group): bool
    {
        $stat = @file_get_contents($folder.'/stat');

        if (false === $stat) {
            return false;
        }

        // After the last parenthesis, because the command name inside them may hold spaces and parentheses.
        [$state, , $processGroup] = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));

        return !in_array($state, ['Z', 'X'], true) && ((int) $processGroup === $group || $this->carriesTheMark($folder));
    }

    private function carriesTheMark(string $folder): bool
    {
        $environment = @file_get_contents($folder.'/environ');

        return false !== $environment && in_array(self::MARK.'='.$this->mark, explode("\0", $environment), true);
    }
}
