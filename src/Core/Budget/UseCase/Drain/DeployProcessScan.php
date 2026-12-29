<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Reads the process table for one deploy session. Its id is the group's id, because setsid made the launcher lead both, and a process can change its group only within its session.
#[Exclude]
final readonly class DeployProcessScan
{
    private const int ESRCH = 3;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        private string $processTable,
        private Closure $signal,
    ) {
    }

    // A process table that cannot be listed shows nothing to be gone, so the group stays present until the deadline.
    public function of(int $session): DeploySessionScan
    {
        $entries = @scandir($this->processTable);

        if (false === $entries) {
            return new DeploySessionScan($session, groupMayBeAlive: true);
        }

        $scan = new DeploySessionScan($session);
        $leadsAnotherSession = [];
        foreach (array_map(intval(...), array_filter($entries, ctype_digit(...))) as $pid) {
            $status = $this->statusOf($pid);
            if ($status instanceof DeployProcessStatus && $status->session !== $session && !$status->isBeingReaped()) {
                $leadsAnotherSession[$pid] = $status->session === $pid;
                if ($pid === $session || $status->group === $session) {
                    $scan = $scan->withItsIdInAnotherSession();
                }

                continue;
            }

            if ($status?->session === $session) {
                $scan = $scan->withAProcess($pid, $status);
            }

            $scan = $this->withTheFindingOf($pid, $status, $scan);
        }

        return $scan->withTheOtherSessions($leadsAnotherSession);
    }

    // The status is read again right before the signal, so a pid another process took since the scan gets none, and only a signal kill(2) delivered counts as sent; the window between this read and kill(2) stays open, because PHP has no pidfd (docs/architecture/lanes.md).
    public function signalTheSame(int $pid, DeployProcessStatus $found, int $signal): bool
    {
        $status = $this->statusOf($pid);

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

    private function statusOf(int $pid): ?DeployProcessStatus
    {
        $path = $this->processTable.'/'.$pid.'/stat';
        $stat = is_file($path) ? @file_get_contents($path) : false;

        return false === $stat ? null : DeployProcessStatus::ofStatLine($stat);
    }

    private function withTheFindingOf(int $pid, ?DeployProcessStatus $status, DeploySessionScan $scan): DeploySessionScan
    {
        if (true === $status?->isBeingReaped()) {
            return $scan->withAVanished($pid);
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
            return is_dir($this->processTable.'/'.$pid) || !$this->foundNoProcess(($this->signal)($pid, 0));
        }

        // A zombie a kill could not reach may have forked after the listing and before it exited, so only one the user may signal counts as gone.
        return !$status->isZombie() || !$this->mayBeSignaled(($this->signal)($pid, 0));
    }
}
