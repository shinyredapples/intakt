<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

final readonly class HeadsInFlightLimit
{
    public const int OFF = 0;

    public function __construct(
        public int $heads,
    ) {
        if ($heads < self::OFF) {
            throw HeadsInFlightLimitMustNotBeNegative::given($heads);
        }
    }

    public function isOff(): bool
    {
        return self::OFF === $this->heads;
    }

    // A count, not a list of waits, because heads awaiting owner approval, on hold or queued for rework have no HeadWait case but still conflict and use CI.
    public function admitsABuildBeside(int $headsInFlight): bool
    {
        if ($headsInFlight < 0) {
            throw HeadsInFlightCountMustNotBeNegative::given($headsInFlight);
        }

        return $this->isOff() || $headsInFlight < $this->heads;
    }
}
