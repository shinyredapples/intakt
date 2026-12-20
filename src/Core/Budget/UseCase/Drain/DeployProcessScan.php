<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Finds what the deploy left: members of its group, members of its session that moved to another group, and processes outside both that carry its marker. Built by the cleanup with its signal, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployProcessScan
{
    // A busy host where processes keep ending can keep each listing unsettled; past this many the scan proves nothing and the next round tries again.
    private const int MOST_LISTINGS = 10;

    public const int ESRCH = 3;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        private DeployProcessTable $table,
        private Closure $signal,
    ) {
    }

    // The listing and the reads are not atomic: a process that ended after the listing may have forked a child the listing missed. That child was forked before its parent ended, so a fresh listing holds it. Each listing reads every pid again, because a pid can be reused, and a process counts as the same only with the same start time; the scan settles once a listing shows no process that ended since the one before.
    #[NoDiscard]
    public function scan(DeployLaunch $launch): DeployScan
    {
        $seen = [];
        $previous = [];

        for ($listings = 0; $listings < self::MOST_LISTINGS; ++$listings) {
            $listing = $this->table->pids();

            if (null === $listing) {
                return DeployScan::unsettled($seen);
            }

            $read = [];

            foreach ($listing as $pid) {
                $status = $this->table->statusOf($pid);
                $read[$pid] = [$this->findingOf($pid, $status, $launch), $status?->startedAt];
            }

            $newlyEnded = self::hasNewlyEnded($read, $seen) || self::hasReplacedALiveOne($read, $previous);
            $seen = self::keepingTheLive($seen, $read);
            $previous = $read;

            if (!$newlyEnded) {
                return DeployScan::settled($seen);
            }
        }

        return DeployScan::unsettled($seen);
    }

    // kill(2) fails with ESRCH only when no such process is left, so nothing could have escaped the signal.
    public function signal(int $target, int $signal): bool
    {
        return in_array($this->errorOf($target, $signal), [0, self::ESRCH], true);
    }

    // The error number itself, so the cleanup can tell a group that is gone (ESRCH) from a refused signal and stop signaling it.
    public function errorOf(int $target, int $signal): int
    {
        return ($this->signal)($target, $signal);
    }

    // The pid the scan found may have ended and been reused since, so the signal goes only to a live process that still has the start time the scan read; PHP offers no pidfd to close the short gap between this read and kill(2).
    public function signalTheSame(int $pid, int $startedAt, int $signal): void
    {
        $now = $this->table->statusOf($pid);

        if ($now instanceof DeployProcessStatus && !$now->isZombie() && $now->startedAt === $startedAt) {
            ($this->signal)($pid, $signal);
        }
    }

    private function findingOf(int $pid, ?DeployProcessStatus $status, DeployLaunch $launch): DeployProcessFinding
    {
        return match (true) {
            !$status instanceof DeployProcessStatus => $this->findingOfAnUnreadStatus($pid),
            $status->group === $launch->group => $status->isZombie() ? $this->findingOfAZombieMember($pid) : DeployProcessFinding::Member,
            // setsid gave the session the group's id, so a member that moved to another group within it is still found, also with a cleared environment.
            $launch->holdsTheSessionOf($status) => $status->isZombie() ? DeployProcessFinding::Ended : DeployProcessFinding::Outsider,
            $status->session === $launch->group => $status->isZombie() ? DeployProcessFinding::Ended : $this->findingOfANewcomerToTheSession($status, $launch),
            // Checked before the zombie state, so a zombie that cannot be the deploy's forces no further listing.
            $launch->startedBefore($status) => DeployProcessFinding::Unrelated,
            $status->isZombie() => DeployProcessFinding::Ended,
            default => $this->findingByTheMarker($status, $launch),
        };
    }

    // A missing folder can also be one whose metadata cannot be read, so only a signal-zero kill that finds no such process shows a listed process to be gone.
    private function findingOfAnUnreadStatus(int $pid): DeployProcessFinding
    {
        return $this->table->hasFolder($pid) || self::ESRCH !== ($this->signal)($pid, 0) ? DeployProcessFinding::Undetermined : DeployProcessFinding::Ended;
    }

    // A zombie of the group the group kill could not reach may have forked after the listing and before it exited, so only one the user may signal counts as ended.
    private function findingOfAZombieMember(int $pid): DeployProcessFinding
    {
        return $this->signal($pid, 0) ? DeployProcessFinding::Ended : DeployProcessFinding::Undetermined;
    }

    // A process in a session that may no longer be the deploy's is never signaled for its session alone; without the marker it may still be a child of an outsider found before, so it is undetermined rather than unrelated.
    private function findingOfANewcomerToTheSession(DeployProcessStatus $status, DeployLaunch $launch): DeployProcessFinding
    {
        $finding = $this->findingByTheMarker($status, $launch);

        return DeployProcessFinding::Unrelated === $finding ? DeployProcessFinding::Undetermined : $finding;
    }

    private function findingByTheMarker(DeployProcessStatus $status, DeployLaunch $launch): DeployProcessFinding
    {
        $environment = $this->table->environmentOf($status->pid);

        if (null !== $environment && $launch->isMarkedIn($environment)) {
            return DeployProcessFinding::Outsider;
        }

        // A marked process can fork and exit between its status read and its environment read; the kernel then shows the zombie's environment empty, or none once it is gone, so only a process still the same and alive after the read is judged by what it showed.
        $now = $this->table->statusOf($status->pid);

        return match (true) {
            !$now instanceof DeployProcessStatus => $this->findingOfAnUnreadStatus($status->pid),
            $now->isZombie() || $now->startedAt !== $status->startedAt => DeployProcessFinding::Ended,
            null !== $environment => DeployProcessFinding::Unrelated,
            default => $this->findingByTheUser($status->pid),
        };
    }

    // An environment that cannot be read cannot show whether the deploy started the process. One that holds none of this user's ids could not be signaled anyway; any other is undetermined, so the cleanup ends not cleaned up rather than trust it.
    private function findingByTheUser(int $pid): DeployProcessFinding
    {
        $ids = $this->table->userIdsOf($pid);

        if (null === $ids) {
            return $this->findingOfAnUnreadStatus($pid);
        }

        return [] === array_intersect($ids, [posix_getuid(), posix_geteuid()]) ? DeployProcessFinding::Unrelated : DeployProcessFinding::Undetermined;
    }

    // A zombie the scan already showed ended with the same start time forked nothing since, so it lets the scan settle; a process gone before its read may be a reused pid, so it never does.
    /**
     * @param array<int, array{DeployProcessFinding, int|null}> $read
     * @param array<int, array{DeployProcessFinding, int|null}> $seen
     */
    private static function hasNewlyEnded(array $read, array $seen): bool
    {
        foreach ($read as $pid => [$finding, $startedAt]) {
            $unchanged = null !== $startedAt && [DeployProcessFinding::Ended, $startedAt] === ($seen[$pid] ?? null);

            if (DeployProcessFinding::Ended === $finding && !$unchanged) {
                return true;
            }
        }

        return false;
    }

    // A pid the listing before showed alive that now holds another start time is a new process, so the earlier one ended in between and may have forked a child the listing missed.
    /**
     * @param array<int, array{DeployProcessFinding, int|null}> $read
     * @param array<int, array{DeployProcessFinding, int|null}> $previous
     */
    private static function hasReplacedALiveOne(array $read, array $previous): bool
    {
        return array_any($read, static fn (array $process, int $pid): bool => self::replaces($process, $previous[$pid] ?? null));
    }

    // A process an earlier listing of this scan showed alive keeps that finding when a later one lacks it, shows a new process under its pid, or shows it without what made it the deploy's (it may have forked a marked child and then cleared its environment with exec), so only a later scan can show it gone.
    /**
     * @param array<int, array{DeployProcessFinding, int|null}> $seen
     * @param array<int, array{DeployProcessFinding, int|null}> $read
     *
     * @return array<int, array{DeployProcessFinding, int|null}>
     */
    private static function keepingTheLive(array $seen, array $read): array
    {
        foreach ($read as $pid => $process) {
            $earlier = $seen[$pid] ?? null;

            if (null === $earlier || !$earlier[0]->mayBeTheDeploysAndAlive() || ($process[0]->mayBeTheDeploysAndAlive() && !self::replaces($process, $earlier))) {
                $seen[$pid] = $process;
            }
        }

        return $seen;
    }

    /**
     * @param array{DeployProcessFinding, int|null}      $process
     * @param array{DeployProcessFinding, int|null}|null $earlier
     */
    private static function replaces(array $process, ?array $earlier): bool
    {
        return null !== $earlier && null !== $earlier[1] && null !== $process[1] && $earlier[1] !== $process[1]
            && $earlier[0]->mayBeTheDeploysAndAlive();
    }
}
