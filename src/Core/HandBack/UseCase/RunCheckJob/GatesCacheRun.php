<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\RunCheckJob;

use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use Intakt\Core\HandBack\Infrastructure\GatesCacheLease;
use Intakt\Core\Job\Contract\JobKeptFolder;
use Intakt\Plugin\Gate\Contract\GatesCacheStep;
use Symfony\Component\Lock\LockInterface;

// One check's own folder for the gates cache, never the store, so nothing the job writes reaches an entry unless the orchestrator copies it.
final readonly class GatesCacheRun
{
    public function __construct(
        public GatesCacheStep $step,
        // The step that gets the folder in this check, because main's check runs another one than a hand-back's.
        public string $gateStep,
        public GatesCacheOrigin $origin,
        public JobKeptFolder $folder,
        public LockInterface $lock,
        public ?GatesCacheLease $lease,
    ) {
    }

    // Must keep this order, because docker/job/check.sh reads the values by position.
    /**
     * @return list<string>
     */
    public function scriptArguments(): array
    {
        $warmFrom = $this->lease instanceof GatesCacheLease ? ['--warm-from', CheckHeadInJob::GATES_CACHE, $this->lease->commit, (string) $this->lease->ageInMinutes] : [];

        return ['--gates-cache', $this->step->variable, $this->gateStep, ...$warmFrom];
    }
}
