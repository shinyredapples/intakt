<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowUse;
use Symfony\Component\Clock\ClockInterface;

// Not the StartGuard itself, because BudgetGuard asks it only once no hold of the account or the install refuses the start.
final readonly class CeilingStartGuard
{
    public const int TRUSTED_FOR_SECONDS = 1800;
    public const int PARALLEL_TRUSTED_FOR_SECONDS = 300;
    public const float PARALLEL_MARGIN = 10.0;

    /**
     * @param array<string, float> $ceilings
     */
    public function __construct(
        private MeasuredUse $measured,
        private ClockInterface $clock,
        private array $ceilings,
        private ?EnabledAccounts $pool = null,
    ) {
    }

    public function decide(Account $account, int $callsRunning): StartDecision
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

    // A reading older than the probe interval counts as unknown, and so does an account without a current reading; unlike decide(), an old reading at the ceiling leaves no account out, because an unknown account must stay eligible when no trusted one has room.
    public function roomOf(Account $account): AccountRoom
    {
        $uses = $this->currentUsesOf($account);
        $fresh = array_filter($uses->byWindow, static fn (WindowUse $use): bool => $use->ageInSeconds <= self::TRUSTED_FOR_SECONDS);
        $trusted = [] !== $uses->byWindow && count($fresh) === count($uses->byWindow);
        $holding = $this->lastToStopHolding(new CurrentUses($fresh, $uses->pace));
        if ($holding instanceof UsageWindow) {
            return new AccountRoom($holding, $this->holdsUntil($holding, new CurrentUses($fresh, $uses->pace)), $trusted);
        }

        $known = array_filter(array_map(static fn (WindowUse $use): ?DateTimeImmutable => $use->usage->resetsAt, $uses->byWindow), static fn (?DateTimeImmutable $resetsAt): bool => $resetsAt instanceof DateTimeImmutable);
        usort($known, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return new AccountRoom(null, array_first($known), $trusted);
    }

    private function currentUsesOf(Account $account): CurrentUses
    {
        $uses = [];
        foreach (UsageWindow::cases() as $window) {
            $use = $this->measured->of($account, $window);
            if ($use instanceof WindowUse && !$this->hasReset($use, $window)) {
                $uses[$window->value] = $use;
            }
        }

        return new CurrentUses($uses, new WeekPace($this->poolWeeklies($account), $this->ceilings[UsageWindow::Weekly->value]));
    }

    // A reset window starts empty, so its reading says nothing any more; without a reset time, one window's length is when it reset at the latest.
    private function hasReset(WindowUse $use, UsageWindow $window): bool
    {
        $resetsAt = $use->usage->resetsAt;
        if (!$resetsAt instanceof DateTimeImmutable) {
            return $use->ageInSeconds >= $window->seconds();
        }

        return $resetsAt <= $this->clock->now();
    }

    // Only a reading that names its reset says how far an account is into its own week. Another account's reading counts only while trusted, because its use may have grown since and a stale low reading would lift the pace; the account's own reading counts until its reset, as a lower bound, like its ceilings. A guard built without a pool paces its account alone.
    /**
     * @return list<array{used: float, resetsAt: DateTimeImmutable, trustedUntil: ?DateTimeImmutable}>
     */
    private function poolWeeklies(Account $account): array
    {
        $weeklies = [];
        foreach ($this->poolOf($account) as $member) {
            $weekly = $this->measured->of($member, UsageWindow::Weekly);
            $resetsAt = $weekly?->usage->resetsAt;
            if ($weekly instanceof WindowUse && $resetsAt instanceof DateTimeImmutable && !$this->hasReset($weekly, UsageWindow::Weekly)) {
                $trustedUntil = $member->key() === $account->key() ? null : $this->clock->now()->modify(sprintf('%+d seconds', self::TRUSTED_FOR_SECONDS - $weekly->ageInSeconds));
                $weeklies[] = ['used' => $weekly->usage->usedPercent, 'resetsAt' => $resetsAt, 'trustedUntil' => $trustedUntil];
            }
        }

        return $weeklies;
    }

    /**
     * @return list<Account>
     */
    private function poolOf(Account $account): array
    {
        if (!$this->pool instanceof EnabledAccounts) {
            return [$account];
        }

        return array_merge(...array_map($this->pool->of(...), Provider::cases()));
    }

    // With both windows at their ceiling the account is free only once the last of them stops holding it, and a window whose end is unknown holds it longest; the weekly window comes first, so it is the cause named when both end together.
    private function lastToStopHolding(CurrentUses $uses): ?UsageWindow
    {
        $atCeiling = array_filter([UsageWindow::Weekly, UsageWindow::FiveHour], fn (UsageWindow $window): bool => $uses->of($window) instanceof WindowUse && $uses->of($window)->usage->usedPercent >= $this->ceilingOf($window, $uses, 0.0));
        usort($atCeiling, fn (UsageWindow $one, UsageWindow $other): int => ($this->holdsUntil($other, $uses)?->getTimestamp() ?? PHP_INT_MAX) <=> ($this->holdsUntil($one, $uses)?->getTimestamp() ?? PHP_INT_MAX));

        return array_first($atCeiling);
    }

    // A short window below its configured ceiling is held only by the pool's weekly pace, so it frees at the first of its own reset and the moment the pace no longer holds it.
    private function holdsUntil(UsageWindow $window, CurrentUses $uses): ?DateTimeImmutable
    {
        $use = $uses->of($window);
        $resetsAt = $use?->usage->resetsAt;
        if (UsageWindow::Weekly === $window || !$use instanceof WindowUse || $use->usage->usedPercent >= $this->ceilings[$window->value]) {
            return $resetsAt;
        }

        $ends = array_filter([$resetsAt, $this->paceReleases($use, $uses->pace)], static fn (?DateTimeImmutable $end): bool => $end instanceof DateTimeImmutable);

        return [] === $ends ? null : min($ends);
    }

    // The readings stand still until the next probe, so the pace changes only as the weeks advance and as accounts leave the pool (a week resets, another account's reading grows too old); an account leaving can hold the window again, so each stretch between two leavings is searched in turn, and after the last one no account counts and nothing holds.
    private function paceReleases(WindowUse $short, WeekPace $pace): ?DateTimeImmutable
    {
        $now = $this->clock->now();
        if (!$this->heldByPaceAt($short, $pace, $now)) {
            return null;
        }

        $from = $now->getTimestamp();
        foreach ($pace->changesAfter($now) as $change) {
            $release = $this->firstFreeSecond($short, $pace, $from, $change);
            if ($release instanceof DateTimeImmutable) {
                return $release;
            }

            $from = $change;
        }

        return $this->heldByPaceAt($short, $pace, $this->second($from)) ? null : $this->second($from);
    }

    // Within one stretch only the elapsed weeks move the paced ceiling, which only rises, so the first second the same comparison as decide() admits is found by halving, because the pool's mean has no closed form.
    private function firstFreeSecond(WindowUse $short, WeekPace $pace, int $from, int $until): ?DateTimeImmutable
    {
        if (!$this->heldByPaceAt($short, $pace, $this->second($from))) {
            return $this->second($from);
        }

        $low = $from;
        $high = $until - 1;
        if ($high <= $low || $this->heldByPaceAt($short, $pace, $this->second($high))) {
            return null;
        }

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            if ($this->heldByPaceAt($short, $pace, $this->second($middle))) {
                $low = $middle;

                continue;
            }

            $high = $middle;
        }

        return $this->second($high);
    }

    private function second(int $timestamp): DateTimeImmutable
    {
        return $this->clock->now()->setTimestamp($timestamp);
    }

    // Same comparison as windowAtCeiling() with no margin, so the reported release is the second decide() first admits.
    private function heldByPaceAt(WindowUse $short, WeekPace $pace, DateTimeImmutable $at): bool
    {
        return $short->usage->usedPercent >= $pace->allowed($this->ceilings[UsageWindow::FiveHour->value], $at);
    }

    // Any age short of the reset counts here, because use only grows until the reset, so an old reading at the ceiling is still at it.
    private function reachesCeiling(CurrentUses $uses, float $margin): bool
    {
        return $this->windowAtCeiling($uses, $margin) instanceof UsageWindow;
    }

    private function windowAtCeiling(CurrentUses $uses, float $margin): ?UsageWindow
    {
        return array_find([UsageWindow::Weekly, UsageWindow::FiveHour], fn (UsageWindow $window): bool => $uses->of($window) instanceof WindowUse && $uses->of($window)->usage->usedPercent >= $this->ceilingOf($window, $uses, $margin));
    }

    private function ceilingOf(UsageWindow $window, CurrentUses $uses, float $margin): float
    {
        return $this->ceilings[$window->value]
            |> (fn (float $ceiling): float => UsageWindow::FiveHour === $window ? $uses->pace->allowed($ceiling, $this->clock->now()) : $ceiling)
            |> (static fn (float $ceiling): float => $ceiling - $margin);
    }

    private function everyWindowReadWithin(CurrentUses $uses, int $seconds): bool
    {
        foreach (UsageWindow::cases() as $window) {
            $use = $uses->of($window);
            if (!$use instanceof WindowUse || $use->ageInSeconds > $seconds) {
                return false;
            }
        }

        return true;
    }
}
