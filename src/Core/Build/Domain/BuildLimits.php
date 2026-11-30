<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class BuildLimits
{
    // The session's time allowance, here because the runaway ceiling on the orchestrator's clock rests on it, and the build script cuts its session at the same mark.
    public const int SESSION_SECONDS = 3000;

    public function __construct(
        public int $allowanceTokens,
        public int $idleSeconds,
        public int $ceilingTokens,
        public int $taskTotalTokens,
        public int $taskTotalSeconds,
    ) {
        if (min($allowanceTokens, $idleSeconds, $ceilingTokens, $taskTotalTokens, $taskTotalSeconds) < 1) {
            throw new BuildLimitsRefused(sprintf('Every build limit must be at least 1, not allowance %d, idle %d s, ceiling %d, per-task total %d and per-task total %d s.', $allowanceTokens, $idleSeconds, $ceilingTokens, $taskTotalTokens, $taskTotalSeconds));
        }

        if ($ceilingTokens < $allowanceTokens) {
            throw new BuildLimitsRefused(sprintf('The runaway ceiling of %d tokens is below the allowance of %d tokens.', $ceilingTokens, $allowanceTokens));
        }

        // Not below one session, because the runaway ceiling stops every session there anyway and a lower total would end the first build before it.
        if ($taskTotalSeconds < self::SESSION_SECONDS) {
            throw new BuildLimitsRefused(sprintf('The per-task total of %d s is below the session allowance of %d s.', $taskTotalSeconds, self::SESSION_SECONDS));
        }
    }
}
