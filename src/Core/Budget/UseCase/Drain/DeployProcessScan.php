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
    // Each further listing reads only the processes the one before lacked, so a busy host settles in a few; past this many the scan proves nothing and the next round tries again.
    private const int MOST_LISTINGS = 10;

    private const int ESRCH = 3;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        private DeployProcessTable $table,
        private Closure $signal,
    ) {
    }

    // The listing and the reads are not atomic: a process that ended after the listing may have forked a child the listing missed. That child was forked before its parent ended, so a fresh listing holds it among the pids the one before lacked; only those are read, until a listing adds no process that ended.
    #[NoDiscard]
    public function scan(DeployLaunch $launch): DeployScan
    {
        $findings = [];
        $listing = [];

        for ($listings = 0; $listings < self::MOST_LISTINGS; ++$listings) {
            $previous = $listing;
            $listing = $this->table->pids();

            if (null === $listing) {
                return DeployScan::unsettled($findings);
            }

            $new = array_values(array_diff($listing, $previous));
            $pass = array_combine($new, array_map(fn (int $pid): DeployProcessFinding => $this->findingOf($pid, $launch), $new));
            $findings = array_replace($findings, $pass);

            if (!in_array(DeployProcessFinding::Ended, $pass, true)) {
                return DeployScan::settled($findings);
            }
        }

        return DeployScan::unsettled($findings);
    }

    // kill(2) fails with ESRCH only when no such process is left, so nothing could have escaped the signal.
    public function signal(int $target, int $signal): bool
    {
        return in_array(($this->signal)($target, $signal), [0, self::ESRCH], true);
    }

    private function findingOf(int $pid, DeployLaunch $launch): DeployProcessFinding
    {
        $status = $this->table->statusOf($pid);

        return match (true) {
            !$status instanceof DeployProcessStatus => $this->findingOfAnUnreadStatus($pid),
            $status->isZombie() => $this->findingOfAZombie($status, $launch),
            $status->group === $launch->group => DeployProcessFinding::Member,
            // setsid gave the session the group's id, so a member that moved to another group within it is still found, also with a cleared environment.
            $status->session === $launch->group => DeployProcessFinding::Outsider,
            $launch->startedBefore($status) => DeployProcessFinding::Unrelated,
            default => $this->findingByTheMarker($status, $launch),
        };
    }

    // A missing folder can also be one whose metadata cannot be read, so only a signal-zero kill that finds no such process shows a listed process to be gone.
    private function findingOfAnUnreadStatus(int $pid): DeployProcessFinding
    {
        return $this->table->hasFolder($pid) || self::ESRCH !== ($this->signal)($pid, 0) ? DeployProcessFinding::Undetermined : DeployProcessFinding::Ended;
    }

    // A zombie of the group the group kill could not reach may have forked after the listing and before it exited, so only one the user may signal counts as ended; any other zombie was never meant to be reached by that kill.
    private function findingOfAZombie(DeployProcessStatus $status, DeployLaunch $launch): DeployProcessFinding
    {
        return $status->group !== $launch->group || $this->signal($status->pid, 0) ? DeployProcessFinding::Ended : DeployProcessFinding::Undetermined;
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
}
