<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowUse;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

// Not the StartGuard itself, because BudgetGuard asks it only once no hold of the account or the install refuses the start.
final readonly class CeilingStartGuard
{
    public const int TRUSTED_FOR_SECONDS = 1800;
    public const int PARALLEL_TRUSTED_FOR_SECONDS = 300;
    public const float PARALLEL_MARGIN = 10.0;
    // Bounds the correction of the closed form, because its float error is far below one second and the stepping must never run without end.
    private const int PACE_CORRECTION_SECONDS = 3;

    /**
     * @param array<string, float> $ceilings
     */
    public function __construct(
        private MeasuredUse $measured,
        private ClockInterface $clock,
        private array $ceilings,
        private CeilingOverrides $overrides = new NoCeilingOverrides(),
    ) {
    }

    // Overrides are asked on every call, not once at construction, so a long-lived worker sees a new override at once and the configured ceilings come back at its exact expiry.
    public function decide(Account $account, int $callsRunning): StartDecision
    {
        $now = $this->clock->now();

        return $this->frozenAt($now)->under($this->overrides->activeFor($account, $now))->decideUnderOwnCeilings($account, $callsRunning);
    }

    // A reading older than the probe interval counts as unknown, and so does an account without a current reading; unlike decide(), an old reading at the ceiling leaves no account out, because an unknown account must stay eligible when no trusted one has room.
    public function roomOf(Account $account): AccountRoom
    {
        $now = $this->clock->now();

        return $this->frozenAt($now)->roomUnder($this->overrides->activeFor($account, $now), $account);
    }

    // The clock is read once per call and every check of the call sees that instant, so an expiry and a reset passing during the call cannot pair the ceiling before it with the readings after it.
    private function frozenAt(DateTimeImmutable $now): self
    {
        return new self($this->measured, new MockClock($now), $this->ceilings);
    }

    // A hold that outlasts the first expiry is judged again by what applies after it, so a lowered ceiling reports its own end and a raised one never reports a release the configured ceiling would still refuse.
    /**
     * @param array<string, ActiveCeiling> $active
     */
    private function roomUnder(array $active, Account $account): AccountRoom
    {
        $room = $this->under($active)->roomUnderOwnCeilings($account);
        if ([] === $active || !$room->atCeiling instanceof UsageWindow) {
            return $room;
        }

        $firstEnd = min(array_map(static fn (ActiveCeiling $ceiling): DateTimeImmutable => $ceiling->until, $active));
        $release = $room->resetsAt;
        // Strictly before, because at the expiry itself the configured ceilings already apply and may still hold the account after the reset.
        if ($release instanceof DateTimeImmutable && $release < $firstEnd) {
            return new AccountRoom($room->atCeiling, $release, $room->trusted);
        }

        $remaining = array_filter($active, static fn (ActiveCeiling $ceiling): bool => $ceiling->until > $firstEnd);
        $after = $this->roomUnder($remaining, $account);
        if (!$after->atCeiling instanceof UsageWindow) {
            return new AccountRoom($room->atCeiling, $firstEnd, $room->trusted);
        }

        return new AccountRoom($after->atCeiling, $after->resetsAt instanceof DateTimeImmutable ? max($firstEnd, $after->resetsAt) : null, $room->trusted);
    }

    /**
     * @param array<string, ActiveCeiling> $active
     */
    private function under(array $active): self
    {
        return [] === $active ? $this : new self($this->measured, $this->clock, [...$this->ceilings, ...array_map(static fn (ActiveCeiling $ceiling): float => $ceiling->ceiling, $active)]);
    }

    private function decideUnderOwnCeilings(Account $account, int $callsRunning): StartDecision
    {
        $uses = $this->currentUsesOf($account);

        return match (true) {
            $this->reachesCeiling($uses, 0.0) => StartDecision::AtCeiling,
            0 === $callsRunning => StartDecision::Start,
            !$this->everyWindowReadWithin($uses, self::TRUSTED_FOR_SECONDS) => StartDecision::NoTrustedReading,
            !$this->everyWindowReadWithin($uses, self::PARALLEL_TRUSTED_FOR_SECONDS) => StartDecision::ReadingNotFreshEnough,
            $this->reachesCeiling($uses, self::PARALLEL_MARGIN) => StartDecision::NoMarginForParallelStart,
            default => StartDecision::Start,
        };
    }

    private function roomUnderOwnCeilings(Account $account): AccountRoom
    {
        $uses = $this->currentUsesOf($account);
        $fresh = $this->freshOf($uses);
        $trusted = [] !== $uses && count($fresh) === count($uses);
        $holding = $this->lastToStopHolding($fresh);
        if ($holding instanceof UsageWindow) {
            return new AccountRoom($holding, $this->holdsUntil($holding, $fresh), $trusted);
        }

        $known = array_filter(array_map(static fn (WindowUse $use): ?DateTimeImmutable => $use->usage->resetsAt, $uses), static fn (?DateTimeImmutable $resetsAt): bool => $resetsAt instanceof DateTimeImmutable);
        usort($known, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return new AccountRoom(null, array_first($known), $trusted);
    }

    /**
     * @return array<string, WindowUse>
     */
    private function currentUsesOf(Account $account): array
    {
        $uses = [];
        foreach (UsageWindow::cases() as $window) {
            $use = $this->measuredAtNow($this->measured->of($account, $window));
            if ($use instanceof WindowUse && !$this->hasReset($use, $window)) {
                $uses[$window->value] = $use;
            }
        }

        return $uses;
    }

    // The store measures a reading's age on its own clock, read after the guard's, so the age is measured again at the guard's instant and no reading ages out between the checks of one call.
    private function measuredAtNow(?WindowUse $use): ?WindowUse
    {
        return $use instanceof WindowUse ? new WindowUse($use->usage, $use->takenAt, max(0, $this->clock->now()->getTimestamp() - $use->takenAt->getTimestamp())) : null;
    }

    /**
     * @param array<string, WindowUse> $uses
     *
     * @return array<string, WindowUse>
     */
    private function freshOf(array $uses): array
    {
        return array_filter($uses, static fn (WindowUse $use): bool => $use->ageInSeconds <= self::TRUSTED_FOR_SECONDS);
    }

    // With both windows at their ceiling the account is free only once the last of them stops holding it; the weekly window comes first, so it is the cause named when both end together.
    /**
     * @param array<string, WindowUse> $uses
     */
    private function lastToStopHolding(array $uses): ?UsageWindow
    {
        $atCeiling = $this->windowsHolding($uses);
        usort($atCeiling, fn (UsageWindow $one, UsageWindow $other): int => $this->holdsUntil($other, $uses) <=> $this->holdsUntil($one, $uses));

        return array_first($atCeiling);
    }

    /**
     * @param array<string, WindowUse> $uses
     *
     * @return list<UsageWindow>
     */
    private function windowsHolding(array $uses): array
    {
        return array_values(array_filter([UsageWindow::Weekly, UsageWindow::FiveHour], fn (UsageWindow $window): bool => isset($uses[$window->value]) && $uses[$window->value]->usage->usedPercent >= $this->ceilingOf($window, $uses, 0.0)));
    }

    // A short window below its configured ceiling is held only by the weekly pace, so it frees at the first of its own reset, the weekly reset that ends the week's reading, and the moment the rising pace lifts its ceiling above its use.
    /**
     * @param array<string, WindowUse> $uses
     */
    private function holdsUntil(UsageWindow $window, array $uses): DateTimeImmutable
    {
        $use = $uses[$window->value];
        $resetsAt = $this->resetOf($use, $window);
        $weekly = $uses[UsageWindow::Weekly->value] ?? null;
        $weekResetsAt = $weekly?->usage->resetsAt;
        if (UsageWindow::Weekly === $window || !$weekly instanceof WindowUse || $use->usage->usedPercent >= $this->ceilings[$window->value] || !$weekResetsAt instanceof DateTimeImmutable) {
            return $resetsAt;
        }

        return min(array_filter([$resetsAt, $weekResetsAt, $this->paceReleases($use, $weekly, $weekResetsAt)], static fn (?DateTimeImmutable $end): bool => $end instanceof DateTimeImmutable));
    }

    // Without a reset time, one window's length after the reading is when the window reset at the latest; admission and the reported release share this end, so the release is the second decide() first admits.
    private function resetOf(WindowUse $use, UsageWindow $window): DateTimeImmutable
    {
        return $use->usage->resetsAt ?? $use->takenAt->modify(sprintf('+%d seconds', $window->seconds()));
    }

    // The readings stand still until the next probe, so only the elapsed week moves the paced ceiling; the closed form is only a candidate, because its float rounding can miss the guard's own comparison by a second at an exact boundary, so the same comparison corrects it to the first free second.
    private function paceReleases(WindowUse $short, WindowUse $weekly, DateTimeImmutable $weekResetsAt): ?DateTimeImmutable
    {
        $now = $this->clock->now();
        $release = $this->closedFormPaceRelease($short, $weekly, $weekResetsAt);
        if (!$release instanceof DateTimeImmutable) {
            return null;
        }

        for ($step = 0; $step < self::PACE_CORRECTION_SECONDS && $this->heldByPaceAt($short, $weekly, $release); ++$step) {
            $release = $release->modify('+1 second');
        }

        for ($step = 0; $step < self::PACE_CORRECTION_SECONDS && $release->modify('-1 second') > $now && !$this->heldByPaceAt($short, $weekly, $release->modify('-1 second')); ++$step) {
            $release = $release->modify('-1 second');
        }

        return $release;
    }

    private function closedFormPaceRelease(WindowUse $short, WindowUse $weekly, DateTimeImmutable $weekResetsAt): ?DateTimeImmutable
    {
        $weeklyCeiling = $this->ceilings[UsageWindow::Weekly->value];
        if ($weeklyCeiling <= 0.0) {
            return null;
        }

        $neededShare = $short->usage->usedPercent * $weekly->usage->usedPercent / $this->ceilings[UsageWindow::FiveHour->value] / $weeklyCeiling;
        if ($neededShare >= 1.0) {
            return null;
        }

        $week = UsageWindow::Weekly->seconds();
        $now = $this->clock->now();
        $elapsed = $week - ($weekResetsAt->getTimestamp() - $now->getTimestamp());
        $seconds = (int) floor($neededShare * $week - $elapsed - UsageWindow::FiveHour->seconds()) + 1;

        return $now->modify(sprintf('+%d seconds', max(1, $seconds)));
    }

    // Same comparison as windowAtCeiling() with no margin, so the reported release is the second decide() first admits.
    private function heldByPaceAt(WindowUse $short, WindowUse $weekly, DateTimeImmutable $at): bool
    {
        return $short->usage->usedPercent >= $this->pacedByWeek($this->ceilings[UsageWindow::FiveHour->value], $weekly, $at);
    }

    // A reset window starts empty, so its reading says nothing any more.
    private function hasReset(WindowUse $use, UsageWindow $window): bool
    {
        return $this->resetOf($use, $window) <= $this->clock->now();
    }

    // Any age short of the reset counts here, because use only grows until the reset, so an old reading at the ceiling is still at it.
    /**
     * @param array<string, WindowUse> $uses
     */
    private function reachesCeiling(array $uses, float $margin): bool
    {
        return $this->windowAtCeiling($uses, $margin) instanceof UsageWindow;
    }

    /**
     * @param array<string, WindowUse> $uses
     */
    private function windowAtCeiling(array $uses, float $margin): ?UsageWindow
    {
        return array_find([UsageWindow::Weekly, UsageWindow::FiveHour], fn (UsageWindow $window): bool => isset($uses[$window->value]) && $uses[$window->value]->usage->usedPercent >= $this->ceilingOf($window, $uses, $margin));
    }

    /**
     * @param array<string, WindowUse> $uses
     */
    private function ceilingOf(UsageWindow $window, array $uses, float $margin): float
    {
        return $this->ceilings[$window->value]
            |> (fn (float $ceiling): float => UsageWindow::FiveHour === $window ? $this->pacedByWeek($ceiling, $uses[UsageWindow::Weekly->value] ?? null, $this->clock->now()) : $ceiling)
            |> (static fn (float $ceiling): float => $ceiling - $margin);
    }

    // Ahead of the weekly pace the short window gets the share of its ceiling the pace allows, so the week is not spent by day three.
    private function pacedByWeek(float $ceiling, ?WindowUse $weekly, DateTimeImmutable $at): float
    {
        $pace = $this->weeklyPace($weekly, $at);
        if (null === $pace || !$weekly instanceof WindowUse || $weekly->usage->usedPercent <= $pace) {
            return $ceiling;
        }

        return $ceiling * $pace / $weekly->usage->usedPercent;
    }

    // The pace counts the current five-hour window as already spent, so a week that just reset is not throttled by its first calls.
    private function weeklyPace(?WindowUse $weekly, DateTimeImmutable $at): ?float
    {
        $resetsAt = $weekly?->usage->resetsAt;
        if (!$resetsAt instanceof DateTimeImmutable) {
            return null;
        }

        $week = UsageWindow::Weekly->seconds();
        $elapsed = $week - ($resetsAt->getTimestamp() - $at->getTimestamp());

        return $this->ceilings[UsageWindow::Weekly->value] * min(1.0, max(0, $elapsed + UsageWindow::FiveHour->seconds()) / $week);
    }

    /**
     * @param array<string, WindowUse> $uses
     */
    private function everyWindowReadWithin(array $uses, int $seconds): bool
    {
        foreach (UsageWindow::cases() as $window) {
            $use = $uses[$window->value] ?? null;
            if (null === $use || $use->ageInSeconds > $seconds) {
                return false;
            }
        }

        return true;
    }
}
