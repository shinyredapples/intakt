<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use DateTimeImmutable;
use DateTimeZone;
use NoDiscard;
use Psr\Clock\ClockInterface;

// Spend alone never ends a build, because one still making progress is worth its tokens; the ceiling and the per-task total always hold on the orchestrator's clock, because every token count is the builder's to write and may only bring a stop forward (docs/design/05-architecture/06-budget-and-model-planner.md, "Allowance per task").
final readonly class BuildStopRule
{
    public function __construct(private ClockInterface $clock)
    {
    }

    #[NoDiscard]
    public function startWatching(BuildLimits $limits, BuildProgress $progress, TaskSoFar $earlier = new TaskSoFar(0, 0)): BuildWatch
    {
        $now = $this->clock->now();

        return new BuildWatch($limits, $progress, $now, $now, $earlier);
    }

    #[NoDiscard]
    public function observe(BuildWatch $watch, BuildProgress $progress): BuildWatch
    {
        return $watch->seeing($progress, $this->clock->now());
    }

    // In this order, because several causes can apply at once and only the first is recorded.
    #[NoDiscard]
    public function stopCause(BuildWatch $watch): ?BuildStopCause
    {
        return match (true) {
            $this->reachedTheTaskTotal($watch) => BuildStopCause::PerTaskTotal,
            $this->reachedTheCeiling($watch) => BuildStopCause::RunawayCeiling,
            $this->isUnderItsAllowance($watch), $watch->latest->checkRunning => null,
            $this->isPast($watch->lastProgressAt, $watch->limits->idleSeconds) => BuildStopCause::NoProgress,
            default => null,
        };
    }

    private function reachedTheTaskTotal(BuildWatch $watch): bool
    {
        return $this->isPast($watch->startedAt, $watch->limits->taskTotalSeconds - $watch->earlier->seconds)
            || $watch->latest->taskTokensUsed >= $watch->limits->taskTotalTokens;
    }

    private function reachedTheCeiling(BuildWatch $watch): bool
    {
        return $this->isPast($watch->startedAt, BuildLimits::SESSION_SECONDS)
            || $watch->latest->tokensUsed >= $watch->limits->ceilingTokens;
    }

    private function isUnderItsAllowance(BuildWatch $watch): bool
    {
        return $watch->latest->tokensUsed < $watch->limits->allowanceTokens;
    }

    private function isPast(DateTimeImmutable $since, int $seconds): bool
    {
        // UTC, because adding seconds in a zone's local time can gain an hour when daylight saving time ends.
        $deadline = $since->setTimezone(new DateTimeZone('UTC'))->modify(sprintf('%+d seconds', $seconds));

        return $this->clock->now() >= $deadline;
    }
}
