<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Intakt\Core\Build\Contract\RunningBuildClaims;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// A held slot alone is not work in progress, because a parked rework keeps its slot with no build running; only a running build of a held claim keeps a deploy waiting.
final readonly class DeployIdle
{
    // One second, because a build runs for minutes, so a later look costs the deploy little and spares the database a read every few milliseconds.
    private const int RETRY_SECONDS = 1;

    public function __construct(
        private CurrentBuildClaims $claims,
        private RunningBuildClaims $running,
        // Monotonic, because a wall clock set back during the wait would lengthen it.
        #[Autowire(service: MonotonicClock::class)]
        private ClockInterface $clock,
    ) {
    }

    public function waitUntilIdle(): void
    {
        while (!$this->isIdle()) {
            $this->clock->sleep(self::RETRY_SECONDS);
        }
    }

    public function isIdle(): bool
    {
        $anyRunning = false;

        // Every claim is probed on each pass, so a failing probe of a later claim surfaces while an earlier build still runs.
        foreach ($this->claims->held() as $claim) {
            $anyRunning = $this->running->isRunning($claim) || $anyRunning;
        }

        return !$anyRunning;
    }
}
