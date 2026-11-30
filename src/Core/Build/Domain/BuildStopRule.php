<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use DateTimeImmutable;
use NoDiscard;
use Psr\Clock\ClockInterface;

// Spend alone never ends a build, because one still making progress is worth its tokens (docs/design/05-architecture/06-budget-and-model-planner.md, "Allowance per task").
final readonly class BuildStopRule
{
    public function __construct(private ClockInterface $clock)
    {
    }

    #[NoDiscard]
    public function startWatching(BuildLimits $limits, BuildProgress $progress, TaskSoFar $earlier): BuildWatch
    {
        $now = $this->clock->now();

        return new BuildWatch($limits, $earlier, $now, $progress, $now);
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
        $now = $this->clock->now();

        return match (true) {
            $this->reachedTheTaskTotal($watch, $now) => BuildStopCause::PerTaskTotal,
            $this->reachedTheCeiling($watch, $now) => BuildStopCause::RunawayCeiling,
            $this->isUnderItsAllowance($watch), $watch->latest->checkRunning => null,
            $this->isIdlePastTheLimit($watch, $now) => BuildStopCause::NoProgress,
            default => null,
        };
    }

    // The time holds whatever the counts say, because only the orchestrator's clock is out of the builder's reach; a token count may only bring the stop forward.
    private function reachedTheTaskTotal(BuildWatch $watch, DateTimeImmutable $now): bool
    {
        return $watch->earlier->seconds + $this->secondsBetween($watch->startedAt, $now) >= $watch->limits->taskTotalSeconds
            || $watch->earlier->tokens + $watch->latest->tokensUsed >= $watch->limits->taskTotalTokens;
    }

    private function reachedTheCeiling(BuildWatch $watch, DateTimeImmutable $now): bool
    {
        return $this->secondsBetween($watch->startedAt, $now) >= $watch->limits->ceilingSeconds
            || $watch->latest->tokensUsed >= $watch->limits->ceilingTokens;
    }

    private function isUnderItsAllowance(BuildWatch $watch): bool
    {
        return $watch->latest->tokensUsed < $watch->limits->allowanceTokens;
    }

    private function isIdlePastTheLimit(BuildWatch $watch, DateTimeImmutable $now): bool
    {
        return $this->secondsBetween($watch->lastProgressAt, $now) >= $watch->limits->idleSeconds;
    }

    // From Unix timestamps with their microseconds, because adding seconds in a zone's local time can gain an hour when daylight saving time ends, and a limit of PHP_INT_MAX seconds is past any date.
    private function secondsBetween(DateTimeImmutable $then, DateTimeImmutable $now): float
    {
        return (float) $now->format('U.u') - (float) $then->format('U.u');
    }
}
