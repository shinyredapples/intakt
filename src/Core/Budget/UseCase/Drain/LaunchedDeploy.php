<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use UnexpectedValueException;

// Known limit: a descendant that starts a session of its own and also clears its environment is neither in a tracked process group nor marked, so it is not tracked.
// Built per launch around its process handle, so the container has no reason to hold it.
#[Exclude]
final class LaunchedDeploy
{
    private const string MARK = 'INTAKT_DEPLOY_MARK';

    /** @var array<int, int> */
    private array $groups;

    /** @var list<int> */
    private array $live = [];

    private ?int $exitCode = null;

    /**
     * @param resource $leader
     */
    private function __construct(
        private readonly mixed $leader,
        private readonly string $mark,
        int $group,
    ) {
        $this->groups = [$group => $group];
    }

    // The command is literal arguments, never a shell line, so no word of it is interpreted; `--` keeps a first word that starts with a dash from being read as a setsid option.
    /**
     * @param non-empty-list<string> $command
     */
    public static function start(array $command): ?self
    {
        $mark = bin2hex(random_bytes(16));
        $nowhere = ['file', '/dev/null', 'r'];
        $discard = ['file', '/dev/null', 'w'];
        $leader = @proc_open(['setsid', '--', ...$command], [$nowhere, $discard, $discard], $pipes, null, [...getenv(), self::MARK => $mark]);

        if (false === $leader) {
            return null;
        }

        // The pid is the one the fork returned and stays in the handle after the leader exits and is reaped, so a leader that exits at once still leaves its group tracked; setsid execs in place in a child that leads no group, so this pid is the group id.
        $group = proc_get_status($leader)['pid'];

        if ($group < 1) {
            throw new UnexpectedValueException(sprintf('The deploy command started without a usable process id (%d), so its processes cannot be tracked.', $group));
        }

        return new self($leader, $mark, $group);
    }

    public function hasEnded(): bool
    {
        if (null !== $this->exitCode) {
            return true;
        }

        $status = proc_get_status($this->leader);

        if ($status['running']) {
            return false;
        }

        $this->exitCode = $status['exitcode'];

        return true;
    }

    public function succeeded(): bool
    {
        return 0 === $this->exitCode;
    }

    // False only once no tracked process is live and no tracked group has a member left; the group test comes after the scan, because a member can fork and exit between the scan's listing and its read of that member, and its child then shows only in the group. The leader is reaped first, so it does not hold its group as a zombie.
    public function hasProcessesLeft(): bool
    {
        $this->hasEnded();
        $this->live = $this->liveTrackedProcesses();

        foreach ($this->groups as $group) {
            if ($this->groupIsEmpty($group)) {
                unset($this->groups[$group]);
            }
        }

        return [] !== $this->live || [] !== $this->groups;
    }

    public function signal(int $signal): void
    {
        foreach ($this->groups as $group) {
            posix_kill(-$group, $signal);
        }

        foreach ($this->live as $pid) {
            posix_kill($pid, $signal);
        }
    }

    public function release(): void
    {
        $this->hasEnded();

        if (null !== $this->exitCode) {
            proc_close($this->leader);
        }
    }

    /**
     * @return list<int>
     */
    private function liveTrackedProcesses(): array
    {
        $live = [];
        $directories = glob('/proc/[0-9]*', GLOB_ONLYDIR);

        foreach (false === $directories ? [] : $directories as $directory) {
            $pid = (int) basename($directory);

            if ($this->isTracked($pid)) {
                $live[] = $pid;
            }
        }

        return $live;
    }

    private function isTracked(int $pid): bool
    {
        $stat = @file_get_contents(sprintf('/proc/%d/stat', $pid));

        // The command name may hold spaces and parentheses, so the fields are read after its last parenthesis.
        if (false === $stat || false === ($end = strrpos($stat, ')'))) {
            return false;
        }

        $fields = explode(' ', substr($stat, $end + 2));
        $group = (int) $fields[2];

        if ('Z' === $fields[0]) {
            return false;
        }

        if (isset($this->groups[$group])) {
            return true;
        }

        $environment = @file_get_contents(sprintf('/proc/%d/environ', $pid));

        if (false === $environment || !str_contains($environment, self::MARK.'='.$this->mark."\0")) {
            return false;
        }

        // A marked process that leads a group of its own made that group for the deploy, so its members are tracked too, also those that cleared their environment.
        if ($group === $pid) {
            $this->groups[$group] = $group;
        }

        return true;
    }

    // A group with a member the supervisor may not signal still counts as present, so only "no such process" empties it.
    private function groupIsEmpty(int $group): bool
    {
        return !posix_kill(-$group, 0) && PCNTL_ESRCH === posix_get_last_error();
    }
}
