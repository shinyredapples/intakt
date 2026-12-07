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

    // A running fresh build has no pull request yet but will open one, so it counts as past the limit once the open ones reach it; each build past the limit spends one typical build of the room and the build this would start needs one more, so two slots never spend the same room. An unknown room lifts nothing, because no reading is not a free pass.
    public function isLiftedBy(?float $expiringRoom, int $open, int $freshBuildsRunning): bool
    {
        if ($open < 0 || $freshBuildsRunning < 0) {
            throw HeadsInFlightCountMustNotBeNegative::given(min($open, $freshBuildsRunning));
        }

        return null !== $expiringRoom && $expiringRoom > max(0, $open + $freshBuildsRunning - $this->heads) + 1;
    }
}
