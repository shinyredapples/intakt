<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\ImageVolumes;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Job\Contract\JobSpec;
use Symfony\Component\Clock\ClockInterface;

final readonly class JobContainers
{
    // Ten seconds, because the engine needs a moment to deliver SIGKILL and record the exit, and the slot must not stay held.
    private const int KILL_GRACE_SECONDS = 10;

    // One second, so a connection that breaks at once is not called again in a busy loop until the run time ends.
    private const int RECONNECT_PAUSE_SECONDS = 1;

    // Thirty seconds, because a watcher's idle limit is counted in minutes and each look reads the job's whole output.
    private const int LOOK_SECONDS = 30;

    // A signal the job's command must trap, never SIGKILL or SIGTERM, because winding down is the command's to do: the kill at the deadline keeps no output.
    private const string WIND_DOWN_SIGNAL = 'SIGUSR1';

    public function __construct(
        private DockerEngine $engine,
        private JobContainerDefinition $definition,
        private EgressProxy $egress,
        private ClockInterface $clock,
    ) {
    }

    // The proxy is closed after the job's container is gone, because the engine removes no network a container still uses; $look decides at each look whether to signal the running job to wind down, and $lookAgainBy when its next look is due at the latest, because only the caller can tell.
    /**
     * @param (Closure(Closure(): bool): void)|null    $look
     * @param (Closure(): ?DateTimeImmutable)|null      $lookAgainBy
     */
    public function runToEnd(JobSpec $spec, string $outputDirectory, ?Closure $look = null, ?Closure $lookAgainBy = null): ContainerEnd
    {
        $this->refuseImageVolumes($spec);

        try {
            $end = $this->runInContainer($spec, $this->definition->of($spec, $outputDirectory, $this->egress->open($spec)), $look, $lookAgainBy);
            $this->egress->recordRefusals($spec);

            return $end;
        } finally {
            $this->egress->close($spec);
        }
    }

    // A volume the image declares stays writable under ReadonlyRootfs, so the job could write outside its work area and output directory.
    private function refuseImageVolumes(JobSpec $spec): void
    {
        $volumes = $this->engine->imageVolumes($spec->image);

        if ([] !== $volumes) {
            throw JobRefused::forImageVolumes($spec->image, new ImageVolumes(...$volumes));
        }
    }

    // The log is read before the container is removed, because the engine keeps it only as long as the container.
    /**
     * @param (Closure(Closure(): bool): void)|null $look
     * @param (Closure(): ?DateTimeImmutable)|null   $lookAgainBy
     */
    private function runInContainer(JobSpec $spec, JobContainerRequest $request, ?Closure $look, ?Closure $lookAgainBy): ContainerEnd
    {
        $container = $this->engine->create('intakt-job-'.$spec->id->value, $request->definition);

        try {
            $this->engine->start($container);
            $end = $this->awaitEnd($container, $this->clock->now()->modify(sprintf('+%d seconds', $spec->limits->seconds)), $look, $lookAgainBy);

            return new ContainerEnd($end, $this->engine->standardErrorHead($container, StartCheckLog::MAX_BYTES), $request->mark);
        } finally {
            $this->engine->remove($container);
        }
    }

    // The state decides, never the wait's answer, because the engine answers a wait that failed on its side with 200 while the job still runs.
    /**
     * @param (Closure(Closure(): bool): void)|null $look
     * @param (Closure(): ?DateTimeImmutable)|null   $lookAgainBy
     */
    private function awaitEnd(string $container, DateTimeImmutable $deadline, ?Closure $look, ?Closure $lookAgainBy): JobEnd
    {
        $nextLook = $look instanceof Closure ? $this->nextLook($lookAgainBy) : $deadline;

        // Never called with zero seconds left, because the HTTP client reads a zero duration as no limit.
        while (($seconds = $this->secondsUntil($deadline)) > 0.0) {
            $this->engine->waitForExit($container, min($seconds, max($this->secondsUntil($nextLook), self::RECONNECT_PAUSE_SECONDS)));
            $state = $this->engine->state($container);

            if (!$state->running) {
                return $this->endOf($state);
            }

            if ($look instanceof Closure && 0.0 === $this->secondsUntil($nextLook)) {
                $this->lookAt($container, $look);
                $nextLook = $this->nextLook($lookAgainBy);
            }

            $this->clock->sleep(min(self::RECONNECT_PAUSE_SECONDS, $this->secondsUntil($deadline)));
        }

        return $this->killed($container);
    }

    // The interval's look, or the watcher's own due time when that comes first, because a limit that falls due between two looks must not wait for the second.
    /**
     * @param (Closure(): ?DateTimeImmutable)|null $lookAgainBy
     */
    private function nextLook(?Closure $lookAgainBy): DateTimeImmutable
    {
        $interval = $this->clock->now()->modify(sprintf('+%d seconds', self::LOOK_SECONDS));
        $due = $lookAgainBy instanceof Closure ? $lookAgainBy() : null;

        return $due instanceof DateTimeImmutable && $due < $interval ? $due : $interval;
    }

    private function secondsUntil(DateTimeImmutable $deadline): float
    {
        return max(0.0, (float) $deadline->format('U.u') - (float) $this->clock->now()->format('U.u'));
    }

    private function endOf(ContainerState $state): JobEnd
    {
        return new JobEnd($state->memoryKilled ? JobCause::MemoryKilled : JobCause::Exited, $state->exitCode);
    }

    // Signalled again at every look that asks for it, because a signal that reached the job before its command could act on it would otherwise be lost; the look gets the signal to send, so it learns whether the engine took it.
    /**
     * @param Closure(Closure(): bool): void $look
     */
    private function lookAt(string $container, Closure $look): void
    {
        $look(fn (): bool => $this->engine->signal($container, self::WIND_DOWN_SIGNAL));
    }

    // Classified from the state after the kill, because memory can kill the job in the last pause, and an exit code of a container still running was never confirmed.
    private function killed(string $container): JobEnd
    {
        $this->engine->kill($container);
        $this->engine->waitForExit($container, self::KILL_GRACE_SECONDS);
        $state = $this->engine->state($container);

        if ($state->running) {
            throw DockerEngineFailed::notStoppedAfterKill($container, self::KILL_GRACE_SECONDS);
        }

        return new JobEnd($state->memoryKilled ? JobCause::MemoryKilled : JobCause::TimedOut, $state->exitCode);
    }
}
