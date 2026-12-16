<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use UnexpectedValueException;

// Built per launch around its process handle, so the container has no reason to hold it. Known limits: a process with a cleared environment is tracked only through a group the launch made or a marked process was seen leading, so one that starts a session of its own, or whose marked group leader ended before a cleanup pass saw it, is not tracked; nor is a descendant that holds none of this user's ids, which this user could not signal anyway.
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

    private bool $undetermined = false;

    private ?int $exitCode = null;

    /**
     * @param resource        $leader
     * @param array<int, int> $before
     */
    private function __construct(
        private readonly mixed $leader,
        private readonly string $mark,
        int $group,
        private readonly int $launchedAt,
        private readonly array $before,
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
        $before = self::startTimesBeforeTheLaunch();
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

        return new self($leader, $mark, $group, ListedProcess::read($group)->startedAt ?? max([0, ...$before]), $before);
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

    // False only after a conclusive scan that found no tracked process: one in which no listed process vanished before it was read (a process that forks and exits between the listing and its read leaves a child the listing missed), every listing worked and no process was undetermined. Any other scan proves nothing and the next one decides. The groups are kept until then, so a missed child is still found by its group.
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

    // Every descendant started at or after the leader, so the leader's start time bounds them; /proc/uptime is no clock for it, since a container may report its own. A leader that exits before its status line is read falls back to the newest start in this listing, made just before the launch, and a process found in it with the same start time cannot descend from the launch either.
    /**
     * @return array<int, int>
     */
    private static function startTimesBeforeTheLaunch(): array
    {
        $startTimes = [];

        foreach (self::listing() ?? [] as $pid) {
            $process = ListedProcess::read($pid);

            if ($process instanceof ListedProcess) {
                $startTimes[$pid] = $process->startedAt;
            }
        }

        return $startTimes;
    }

    // A process that ended (vanished, or a zombie) after the listing may have forked a child the listing missed, but that child was forked before its parent ended, so a fresh listing shows it among the pids the last one lacked; only those are read, until a listing adds no ended process. Other processes come and go on a busy host all the time, which made a rule of waiting for a whole pass without any ended process never end there. A process seen untracked or ended by the previous pass can neither join a tracked group (those lie in other sessions) nor gain the random mark, and neither can its children, so it needs no fresh listing.
    private function scan(): bool
    {
        $this->live = [];
        $this->seen = [];
        $this->undetermined = false;
        $listing = self::listing();
        $ended = null === $listing || $this->read($listing);

        for ($listings = 1; null !== $listing && $ended && [] === $this->live && $listings < self::MOST_LISTINGS_PER_SCAN; ++$listings) {
            $previous = $listing;
            $listing = self::listing();
            $ended = null === $listing || $this->read(array_diff($listing, $previous));
        }

        $this->untracked = $this->seen;

        return !$ended && !$this->undetermined;
    }

    // Null when /proc cannot be listed, also when it lists nothing, since it always holds this process: a failed listing cannot show that the deploy's processes are gone.
    /**
     * @return non-empty-list<int>|null
     */
    private static function listing(): ?array
    {
        $directories = glob('/proc/[0-9]*', GLOB_ONLYDIR);

        if (false === $directories || [] === $directories) {
            return null;
        }

        return array_map(static fn (string $directory): int => (int) basename($directory), $directories);
    }

    /**
     * @param array<int> $pids
     */
    private function read(array $pids): bool
    {
        $ended = false;

        foreach ($pids as $pid) {
            $finding = $this->find($pid);

            // Only a process shown to be unrelated or already ended is remembered; an undetermined one may still fork and exit, so the next pass treats its end as new.
            if (ProcessFinding::Tracked === $finding) {
                $this->live[] = $pid;
            } elseif (in_array($finding, [ProcessFinding::Untracked, ProcessFinding::Ended], true)) {
                $this->seen[$pid] = true;
            }

            $this->undetermined = ProcessFinding::Undetermined === $finding || $this->undetermined;
            $ended = $this->endedSinceThePreviousPass($pid, $finding) || $ended;
        }

        return $ended;
    }

    private function find(int $pid): ProcessFinding
    {
        $process = ListedProcess::read($pid);

        if (!$process instanceof ListedProcess) {
            return $this->findUnread($pid);
        }

        // A zombie runs nothing and forks nothing any more, so it counts as gone, also when it is the last member of a tracked group; only what it forked before it ended is left to find.
        if ($process->isZombie()) {
            return ProcessFinding::Ended;
        }

        return isset($this->groups[$process->group]) ? ProcessFinding::Tracked : $this->findByMark($process);
    }

    // A live process whose status line cannot be read may be the deploy's, so only a gone folder counts as vanished and one of this user's keeps the scan inconclusive; a folder of another user is what a /proc mounted with hidepid shows of every process this user could not signal anyway.
    private function findUnread(int $pid): ProcessFinding
    {
        $owner = @fileowner(sprintf('/proc/%d', $pid));

        return match (true) {
            false === $owner => ProcessFinding::Vanished,
            in_array($owner, [posix_getuid(), posix_geteuid()], true) => ProcessFinding::Undetermined,
            default => ProcessFinding::Untracked,
        };
    }

    private function findByMark(ListedProcess $process): ProcessFinding
    {
        $environment = $process->environment();
        $marked = false !== $environment && str_contains($environment, self::MARK.'='.$this->mark."\0");

        // A marked process can fork and exit between the read of its status line and of its environment; the kernel then shows the zombie's environment empty or refuses it, so a fresh look at its status tells an ended process, whose child the listing may lack, from an unmarked or unreadable live one.
        if (!$marked && $process->hasEndedSince()) {
            return ProcessFinding::Ended;
        }

        if (false === $environment) {
            return $this->findWithoutTheEnvironment($process);
        }

        if (!$marked) {
            return ProcessFinding::Untracked;
        }

        // A marked process that leads a group of its own made that group for the deploy, so its members are tracked too, also those that cleared their environment.
        if ($process->group === $process->pid) {
            $this->groups[$process->group] = $process->group;
        }

        return ProcessFinding::Tracked;
    }

    // Not even its own user may read the environment of a process that is not dumpable (it asked so, or it runs a setuid program), so the mark cannot tell whether the deploy started it. One that started before the launch, or was listed just before it, cannot descend from it, and one that holds none of this user's ids could not be signaled; any other one is undetermined, is never signaled, and keeps the scan from proving the cleanup done.
    private function findWithoutTheEnvironment(ListedProcess $process): ProcessFinding
    {
        $ours = $process->holdsOneOfTheseUserIds(posix_getuid(), posix_geteuid());

        if (null === $ours) {
            return ProcessFinding::Vanished;
        }

        $startedBefore = $process->startedAt < $this->launchedAt || ($this->before[$process->pid] ?? null) === $process->startedAt;

        return $startedBefore || !$ours ? ProcessFinding::Untracked : ProcessFinding::Undetermined;
    }

    private function endedSinceThePreviousPass(int $pid, ProcessFinding $finding): bool
    {
        return in_array($finding, [ProcessFinding::Ended, ProcessFinding::Vanished], true) && !isset($this->untracked[$pid]);
    }
}
