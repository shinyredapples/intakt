<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Reads the process table for one deploy: its session, whose id is the group's id, because setsid made the launcher lead both and a process can change its group only within its session, and the processes that left the session with the deploy's marker.
#[Exclude]
final readonly class DeployProcessScan
{
    private const int ESRCH = 3;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        private DeployProcessTable $table,
        private DeployMarkerCheck $marker,
        private Closure $signal,
    ) {
    }

    // A process table that cannot be listed shows nothing to be gone, so the group stays present until the deadline.
    public function of(int $session): DeploySessionScan
    {
        $pids = $this->table->pids();

        if (null === $pids) {
            return new DeploySessionScan($session, groupMayBeAlive: true);
        }

        $scan = new DeploySessionScan($session);
        $inOtherSessions = [];
        $strangers = [];
        foreach ($pids as $pid) {
            $status = $this->table->statusOf($pid);
            if (!$status instanceof DeployProcessStatus || $status->session === $session || $status->isBeingReaped()) {
                $scan = $this->withTheFindingOf($pid, $status, $scan);

                continue;
            }

            $inOtherSessions[$pid] = $status;
            $isOfTheDeploy = $this->marker->isOfTheDeploy($pid, $status);
            if (false === $isOfTheDeploy) {
                $strangers[$pid] = $status;

                continue;
            }

            $scan = $this->withTheDetachedOrUnknown($pid, $status, $isOfTheDeploy, $scan);
        }

        return $scan->withTheOtherSessions($inOtherSessions, $strangers);
    }

    // The status is read again right before the signal, so a pid another process took since the scan gets none, and only a signal kill(2) delivered counts as sent; the window between this read and kill(2) stays open, because PHP has no pidfd (docs/architecture/lanes.md).
    public function signalTheSame(int $pid, DeployProcessStatus $found, int $signal): bool
    {
        $status = $this->table->statusOf($pid);

        if (!$status instanceof DeployProcessStatus || !$status->isTheSameProcessAs($found) || $status->isZombie()) {
            return false;
        }

        return 0 === ($this->signal)($pid, $signal);
    }

    // kill(2) fails with ESRCH only when no such process is left, so nothing could have escaped the signal.
    public function mayBeSignaled(int $error): bool
    {
        return 0 === $error || $this->foundNoProcess($error);
    }

    public function foundNoProcess(int $error): bool
    {
        return self::ESRCH === $error;
    }

    private function withTheFindingOf(int $pid, ?DeployProcessStatus $status, DeploySessionScan $scan): DeploySessionScan
    {
        if (true === $status?->isBeingReaped()) {
            return $scan->withAVanished($pid);
        }

        if ($status instanceof DeployProcessStatus) {
            $scan = $scan->withAProcess($pid, $status);
        }

        if (!$this->mayBeAlive($pid, $status)) {
            return $status instanceof DeployProcessStatus ? $scan->withAZombie($pid, $status) : $scan->withAVanished($pid);
        }

        // Without a start time a process outside the group cannot be told apart from a later one with its pid, so it is never signaled and keeps the scan going.
        if (null === $status?->start || $status->group === $scan->session) {
            return $scan->withAMemberOrAnUnknown();
        }

        return $scan->withAnOutsider($pid, $status);
    }

    private function mayBeAlive(int $pid, ?DeployProcessStatus $status): bool
    {
        // A missing folder can also be one whose metadata cannot be read, so only a signal-zero kill that finds no such process shows a listed process to be gone.
        if (!$status instanceof DeployProcessStatus) {
            return $this->table->hasAFolderFor($pid) || !$this->foundNoProcess(($this->signal)($pid, 0));
        }

        // A zombie a kill could not reach may have forked after the listing and before it exited, so only one the user may signal counts as gone.
        return !$status->isZombie() || !$this->mayBeSignaled(($this->signal)($pid, 0));
    }

    // A zombie has no environment left to name its run, so it is kept with the deploy's zombies, because it may have forked a marked child after the listing. A live process without a readable marker or start time may be the deploy's and cannot safely be signaled, so it only keeps the scan going.
    private function withTheDetachedOrUnknown(int $pid, DeployProcessStatus $status, ?bool $isOfTheDeploy, DeploySessionScan $scan): DeploySessionScan
    {
        if ($status->isZombie()) {
            return $scan->withAZombie($pid, $status);
        }

        return true === $isOfTheDeploy && null !== $status->start ? $scan->withADetached($pid, $status) : $scan->withAnUnknownElsewhere();
    }
}
