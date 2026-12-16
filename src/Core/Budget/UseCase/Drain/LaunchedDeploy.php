<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use UnexpectedValueException;

// Built per launch around its process handle, so the container has no reason to hold it. Known limit: a descendant that starts a session of its own and also clears its environment is neither in a tracked process group nor marked, so it is not tracked.
#[Exclude]
final class LaunchedDeploy
{
    private const string MARK = 'INTAKT_DEPLOY_MARK';

    private const int MOST_LISTINGS_PER_SCAN = 10;

    /** @var array<int, int> */
    private array $groups;

    /** @var list<int> */
    private array $live = [];

    /** @var array<int, true> */
    private array $untracked = [];

    /** @var array<int, true> */
    private array $seen = [];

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

    // False only after a scan that found no tracked process and in which no listed process vanished before it was read: a process that forks and exits between the listing and its read leaves a child the listing missed, so such a scan proves nothing and the next one decides. The groups are kept until then, so that child is still found by its group.
    public function hasProcessesLeft(): bool
    {
        $this->hasEnded();

        if ($this->scan() && [] === $this->live) {
            $this->groups = [];

            return false;
        }

        return true;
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

    // A process that ended (vanished, or a zombie) after the listing may have forked a child the listing missed, but that child was forked before its parent ended, so a fresh listing shows it among the pids the last one lacked; only those are read, until a listing adds no ended process. Other processes come and go on a busy host all the time, which made a rule of waiting for a whole pass without any ended process never end there. A process seen untracked or ended by the previous pass can neither join a tracked group (those lie in other sessions) nor gain the random mark, and neither can its children, so it needs no fresh listing.
    private function scan(): bool
    {
        $this->live = [];
        $this->seen = [];
        $listing = $this->listing();
        $ended = $this->read($listing);

        for ($listings = 1; $ended && [] === $this->live && $listings < self::MOST_LISTINGS_PER_SCAN; ++$listings) {
            $previous = $listing;
            $listing = $this->listing();
            $ended = $this->read(array_diff($listing, $previous));
        }

        $this->untracked = $this->seen;

        return !$ended;
    }

    /**
     * @return list<int>
     */
    private function listing(): array
    {
        $directories = glob('/proc/[0-9]*', GLOB_ONLYDIR);

        return array_map(static fn (string $directory): int => (int) basename($directory), false === $directories ? [] : $directories);
    }

    /**
     * @param array<int> $pids
     */
    private function read(array $pids): bool
    {
        $ended = false;

        foreach ($pids as $pid) {
            $finding = $this->find($pid);

            if (ProcessFinding::Tracked === $finding) {
                $this->live[] = $pid;
            } elseif (ProcessFinding::Vanished !== $finding) {
                $this->seen[$pid] = true;
            }

            $ended = $this->endedSinceThePreviousPass($pid, $finding) || $ended;
        }

        return $ended;
    }

    private function find(int $pid): ProcessFinding
    {
        $stat = @file_get_contents(sprintf('/proc/%d/stat', $pid));

        // The command name may hold spaces and parentheses, so the fields are read after its last parenthesis.
        if (false === $stat || false === ($end = strrpos($stat, ')'))) {
            return ProcessFinding::Vanished;
        }

        $fields = explode(' ', substr($stat, $end + 2));
        $group = (int) $fields[2];

        // A zombie runs nothing and forks nothing any more, so it counts as gone, also when it is the last member of a tracked group; only what it forked before it ended is left to find.
        if ('Z' === $fields[0]) {
            return ProcessFinding::Ended;
        }

        return isset($this->groups[$group]) ? ProcessFinding::Tracked : $this->findByMark($pid, $group);
    }

    private function findByMark(int $pid, int $group): ProcessFinding
    {
        $environment = @file_get_contents(sprintf('/proc/%d/environ', $pid));

        // An environment this user may not read belongs to a process that is still there, so only a missing process counts as vanished.
        if (false === $environment) {
            return is_dir(sprintf('/proc/%d', $pid)) ? ProcessFinding::Untracked : ProcessFinding::Vanished;
        }

        if (!str_contains($environment, self::MARK.'='.$this->mark."\0")) {
            return ProcessFinding::Untracked;
        }

        // A marked process that leads a group of its own made that group for the deploy, so its members are tracked too, also those that cleared their environment.
        if ($group === $pid) {
            $this->groups[$group] = $group;
        }

        return ProcessFinding::Tracked;
    }

    private function endedSinceThePreviousPass(int $pid, ProcessFinding $finding): bool
    {
        return in_array($finding, [ProcessFinding::Ended, ProcessFinding::Vanished], true) && !isset($this->untracked[$pid]);
    }
}
