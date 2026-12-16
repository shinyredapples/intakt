<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\ExecutableFinder;

final readonly class DeployProcesses
{
    private const float POLL_SECONDS = 0.05;

    private const float GRACE_SECONDS = 2.0;

    private const float KILL_SECONDS = 2.0;

    public function __construct(
        #[Autowire(service: MonotonicClock::class)]
        private ClockInterface $clock,
    ) {
    }

    // Cleanup runs on every end, also when the stop check throws, so no deploy process outlives the call.
    /**
     * @param non-empty-list<string> $command
     * @param Closure(): bool        $stopRequested
     */
    #[NoDiscard]
    public function run(array $command, Closure $stopRequested): DeployEnd
    {
        $deploy = $this->canBeLaunched($command[0]) ? LaunchedDeploy::start($command) : null;

        if (!$deploy instanceof LaunchedDeploy) {
            return DeployEnd::LaunchFailed;
        }

        try {
            $end = $this->waitForTheEnd($deploy, $stopRequested);
        } finally {
            $cleanedUp = $this->cleanUp($deploy);
            $deploy->release();
        }

        return $cleanedUp ? $end : DeployEnd::NotCleanedUp;
    }

    private function canBeLaunched(string $program): bool
    {
        if (str_contains($program, '/')) {
            return is_file($program) && is_executable($program);
        }

        return null !== new ExecutableFinder()->find($program);
    }

    /**
     * @param Closure(): bool $stopRequested
     */
    private function waitForTheEnd(LaunchedDeploy $deploy, Closure $stopRequested): DeployEnd
    {
        while (!$deploy->hasEnded()) {
            if ($stopRequested()) {
                return DeployEnd::Stopped;
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }

        return $deploy->succeeded() ? DeployEnd::Succeeded : DeployEnd::Failed;
    }

    // Asked politely first and killed after, because a deploy may need to flush; true only once none is left, a zombie counting as gone.
    private function cleanUp(LaunchedDeploy $deploy): bool
    {
        return $this->stopAll($deploy, SIGTERM) || $this->stopAll($deploy, SIGKILL);
    }

    // The allowance starts at the first signal, so a slow scan can use it up but never skip the signal itself.
    private function stopAll(LaunchedDeploy $deploy, int $signal): bool
    {
        $seconds = SIGKILL === $signal ? self::KILL_SECONDS : self::GRACE_SECONDS;
        $deadline = null;

        while ($deploy->hasProcessesLeft()) {
            if ($deadline instanceof DateTimeImmutable && $this->clock->now() >= $deadline) {
                return false;
            }

            $deadline ??= $this->clock->now()->modify(sprintf('+%d milliseconds', (int) ($seconds * 1000)));
            $deploy->signal($signal);
            $this->clock->sleep(self::POLL_SECONDS);
        }

        return true;
    }
}
