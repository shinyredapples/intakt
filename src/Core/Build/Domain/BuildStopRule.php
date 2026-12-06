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

    #[NoDiscard]
    public function observeNothing(BuildWatch $watch): BuildWatch
    {
        return $watch->seeingNothing();
    }

    // In this order, because several causes can apply at once and only the first is recorded; a stuck pattern needs no idle time, and a running check rules it out, because a long test run is progress.
    #[NoDiscard]
    public function stopCause(BuildWatch $watch): ?BuildStopCause
    {
        $now = $this->clock->now();

        return match (true) {
            $this->reachedTheTaskTotal($watch, $now) => BuildStopCause::PerTaskTotal,
            $this->reachedTheCeiling($watch, $now) => BuildStopCause::RunawayCeiling,
            $this->isUnderItsAllowance($watch), $watch->latest->checkRunning => null,
            default => $watch->latest->steps->stuckPattern() ?? $this->idleCause($watch, $now),
        };
    }

    // The time holds whatever the counts say, because only the orchestrator's clock is out of the builder's reach; earlier totals come off the limit, because adding a huge one would turn the sum into a float.
    private function reachedTheTaskTotal(BuildWatch $watch, DateTimeImmutable $now): bool
    {
        return $this->secondsBetween($watch->startedAt, $now) >= $watch->limits->taskTotalSeconds - $watch->earlier->seconds
            || $watch->latest->tokensUsed >= $watch->limits->taskTotalTokens - $watch->earlier->tokens;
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

    private function idleCause(BuildWatch $watch, DateTimeImmutable $now): ?BuildStopCause
    {
        return $this->secondsBetween($watch->lastProgressAt, $now) >= $watch->limits->idleSeconds ? BuildStopCause::NoProgress : null;
    }

    // Whole seconds from Unix timestamps and microseconds in integers, because a zone's local time can gain an hour when daylight saving time ends, and floats round a difference of exactly a limit to just below it.
    private function secondsBetween(DateTimeImmutable $then, DateTimeImmutable $now): int
    {
        $seconds = $now->getTimestamp() - $then->getTimestamp();
        $microseconds = (int) $now->format('u') - (int) $then->format('u');

        return $microseconds < 0 ? $seconds - 1 : $seconds;
    }
}
