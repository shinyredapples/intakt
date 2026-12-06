<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class BuildLimits
{
    // The seconds one builder session may run, a constant and no setting, because build.sh cuts the session there whatever the limits say.
    public const int SESSION_SECONDS = 3000;

    // The watch starts before the job's container and the script's session do, so its ceiling waits this long past the script's cut and stays the backstop; the job's own limit keeps 600 seconds past the cut, so the session stopped here still has time to bundle.
    public const int CEILING_MARGIN_SECONDS = 300;

    public function __construct(
        public int $allowanceTokens,
        public int $idleSeconds,
        public int $ceilingTokens,
        public int $taskTotalTokens,
        public int $taskTotalSeconds,
        public int $ceilingSeconds = self::SESSION_SECONDS + self::CEILING_MARGIN_SECONDS,
    ) {
        if (min($allowanceTokens, $idleSeconds, $ceilingTokens, $taskTotalTokens, $taskTotalSeconds, $ceilingSeconds) < 1) {
            throw new BuildLimitsRefused(sprintf('Every build limit must be at least 1, not allowance %d, idle %d s, ceiling %d, per-task total %d, per-task total %d s and ceiling %d s.', $allowanceTokens, $idleSeconds, $ceilingTokens, $taskTotalTokens, $taskTotalSeconds, $ceilingSeconds));
        }

        if ($ceilingTokens < $allowanceTokens) {
            throw new BuildLimitsRefused(sprintf('The runaway ceiling of %d tokens is below the allowance of %d tokens.', $ceilingTokens, $allowanceTokens));
        }

        if ($taskTotalSeconds < self::SESSION_SECONDS) {
            throw new BuildLimitsRefused(sprintf('The per-task total of %d seconds is below the session allowance of %d seconds.', $taskTotalSeconds, self::SESSION_SECONDS));
        }
    }
}
