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

    // One clock read per decision, because a reset and an override expiry in the same second must be judged at the same instant.
    public function decide(Account $account, int $callsRunning): StartDecision
    {
        $at = $this->clock->now();
        $uses = $this->currentUsesOf($account, $at);
        $limits = $this->limitsAt($uses, $this->overrides->activeFor($account, $at), $at);

        return match (true) {
            $this->windowAtCeiling($uses, $limits, 0.0) instanceof UsageWindow => StartDecision::AtCeiling,
            0 === $callsRunning => StartDecision::Start,
            !$this->everyWindowTrustedAt($uses, $at, self::TRUSTED_FOR_SECONDS) => StartDecision::NoTrustedReading,
            !$this->everyWindowTrustedAt($uses, $at, self::PARALLEL_TRUSTED_FOR_SECONDS) => StartDecision::ReadingNotFreshEnough,
            $this->windowAtCeiling($uses, $limits, self::PARALLEL_MARGIN) instanceof UsageWindow => StartDecision::NoMarginForParallelStart,
            default => StartDecision::Start,
        };
    }

    // A reading older than the probe interval counts as unknown, and so does an account without a current reading; unlike decide(), an old reading at the ceiling leaves no account out, because an unknown account must stay eligible when no trusted one has room. Once a trusted reading holds the account, every reading still running sets the release, because decide() refuses a start on any of them, old or not.
    public function roomOf(Account $account): AccountRoom
    {
        $at = $this->clock->now();
        $uses = $this->currentUsesOf($account, $at);
        $fresh = array_filter($uses, fn (WindowUse $use): bool => $this->trustedAt($use, $at, self::TRUSTED_FOR_SECONDS));
        $trusted = [] !== $uses && count($fresh) === count($uses);
        $overrides = $this->overrides->activeFor($account, $at);
        if ($this->holdingAt($fresh, $overrides, $at) instanceof UsageWindow) {
            [$holding, $release] = $this->holdOf($uses, $overrides, $at);

            return new AccountRoom($holding, $release, $trusted);
        }

        $known = array_filter(array_map(static fn (WindowUse $use): ?DateTimeImmutable => $use->usage->resetsAt, $uses), static fn (?DateTimeImmutable $resetsAt): bool => $resetsAt instanceof DateTimeImmutable);
        usort($known, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return new AccountRoom(null, array_first($known), $trusted);
    }

    // A first start only, because the budget back-off a relieving override ends refuses first starts too; judged at the placement instant under the overrides already in force there, so a hold that only an older override or the weekly pace causes counts as well.
    public function relievedBy(CeilingOverrideRecord $override): bool
    {
        $at = $override->placedAt;
        $account = new Account($override->provider, $override->account);
        $uses = $this->currentUsesOf($account, $at);
        $inForce = $this->overrides->activeFor($account, $at);

        return $this->windowAtCeiling($uses, $this->limitsAt($uses, $inForce, $at), 0.0) instanceof UsageWindow
            && !$this->windowAtCeiling($uses, $this->limitsAt($uses, $inForce->withNewest($override), $at), 0.0) instanceof UsageWindow;
    }

    /**
     * @return array<string, WindowUse>
     */
    private function currentUsesOf(Account $account, DateTimeImmutable $at): array
    {
        $uses = [];
        foreach (UsageWindow::cases() as $window) {
            $use = $this->measured->of($account, $window, $at);
            if ($use instanceof WindowUse) {
                $uses[$window->value] = $use;
            }
        }

        return $this->stillRunningAt($uses, $at);
    }

    // A reset window starts empty, so its reading says nothing any more.
    /**
     * @param array<string, WindowUse> $uses
     *
     * @return array<string, WindowUse>
     */
    private function stillRunningAt(array $uses, DateTimeImmutable $at): array
    {
        return array_filter($uses, fn (WindowUse $use, string $window): bool => $this->resetOf($use, UsageWindow::from($window)) > $at, ARRAY_FILTER_USE_BOTH);
    }

    // A window whose reset the vendor did not name has reset one window's length after the reading at the latest, so admission, hold release and the ordering of the windows share this one instant and agree on when the account is free.
    private function resetOf(WindowUse $use, UsageWindow $window): DateTimeImmutable
    {
        return $use->usage->resetsAt ?? $use->takenAt->setTimestamp($use->takenAt->getTimestamp())->modify(sprintf('+%d seconds', $window->seconds()));
    }

    // The owner's override in force at that instant replaces the configured ceiling of its window, and the weekly one also sets the pace, so the short window is paced by the week the owner allows.
    /**
     * @param array<string, WindowUse> $uses
     *
     * @return array<string, float>
     */
    private function limitsAt(array $uses, ActiveCeilingOverrides $overrides, DateTimeImmutable $at): array
    {
        $ceilings = $overrides->under($this->ceilings, $at);

        return [...$ceilings, UsageWindow::FiveHour->value => $this->pacedByWeek($ceilings, $uses[UsageWindow::Weekly->value] ?? null, $at)];
    }

    // Ahead of the weekly pace the short window gets the share of its ceiling the pace allows, so the week is not spent by day three.
    /**
     * @param array<string, float> $ceilings
     */
    private function pacedByWeek(array $ceilings, ?WindowUse $weekly, DateTimeImmutable $at): float
    {
        $ceiling = $ceilings[UsageWindow::FiveHour->value];
        $pace = $this->weeklyPace($ceilings[UsageWindow::Weekly->value], $weekly, $at);
        if (null === $pace || !$weekly instanceof WindowUse || $weekly->usage->usedPercent <= $pace) {
            return $ceiling;
        }

        return $ceiling * $pace / $weekly->usage->usedPercent;
    }

    // The pace counts the current five-hour window as already spent, so a week that just reset is not throttled by its first calls.
    private function weeklyPace(float $weeklyCeiling, ?WindowUse $weekly, DateTimeImmutable $at): ?float
    {
        $resetsAt = $weekly?->usage->resetsAt;
        if (!$resetsAt instanceof DateTimeImmutable) {
            return null;
        }

        $week = UsageWindow::Weekly->seconds();
        $elapsed = $week - ($resetsAt->getTimestamp() - $at->getTimestamp());

        return $weeklyCeiling * min(1.0, max(0, $elapsed + UsageWindow::FiveHour->seconds()) / $week);
    }

    // Any age short of the reset counts here, because use only grows until the reset, so an old reading at the ceiling is still at it; the weekly window comes first, so it is the cause named when both hold.
    /**
     * @param array<string, WindowUse> $uses
     * @param array<string, float>     $limits
     */
    private function windowAtCeiling(array $uses, array $limits, float $margin): ?UsageWindow
    {
        return array_find([UsageWindow::Weekly, UsageWindow::FiveHour], static fn (UsageWindow $window): bool => isset($uses[$window->value]) && $uses[$window->value]->usage->usedPercent >= $limits[$window->value] - $margin);
    }

    /**
     * @param array<string, WindowUse> $uses
     */
    private function everyWindowTrustedAt(array $uses, DateTimeImmutable $at, int $seconds): bool
    {
        foreach (UsageWindow::cases() as $window) {
            $use = $uses[$window->value] ?? null;
            if (null === $use || !$this->trustedAt($use, $at, $seconds)) {
                return false;
            }
        }

        return true;
    }

    // The trust ends a whole number of seconds after the reading was taken, never the clock minus an age, so admission and the release search draw the line at the same second and a reading exactly at the limit still counts.
    private function trustedAt(WindowUse $use, DateTimeImmutable $at, int $seconds): bool
    {
        return $at->getTimestamp() <= $use->takenAt->getTimestamp() + $seconds;
    }

    /**
     * @param array<string, WindowUse> $uses
     */
    private function holdingAt(array $uses, ActiveCeilingOverrides $overrides, DateTimeImmutable $at): ?UsageWindow
    {
        $running = $this->stillRunningAt($uses, $at);

        return $this->windowAtCeiling($running, $this->limitsAt($running, $overrides, $at), 0.0);
    }

    // The release is the first whole second at which a solo start is admitted, since a start is decided at the second the clock shows: no window holds the account under the ceilings in force then, because a reset can coincide with an override expiry that lets another window's configured ceiling hold it; between two resets or expiries only the rising weekly pace can free it, and the window holding the account in the last stretch is the cause. A reading losing its trust changes nothing here, because a solo start ignores trust.
    /**
     * @param array<string, WindowUse> $uses
     *
     * @return array{?UsageWindow, DateTimeImmutable}
     */
    private function holdOf(array $uses, ActiveCeilingOverrides $overrides, DateTimeImmutable $at): array
    {
        $cause = null;
        $from = $at->setTimestamp($at->getTimestamp());
        foreach ($this->changesAfter($uses, $overrides, $at) as $change) {
            $holding = $this->holdingAt($uses, $overrides, $from);
            if (!$holding instanceof UsageWindow) {
                return [$cause, $from];
            }

            $cause = $holding;
            $paced = $this->paceFreesFrom($uses, $overrides, $from);
            if ($paced instanceof DateTimeImmutable && $paced < $change) {
                return [$cause, $paced];
            }

            $from = $change;
        }

        return [$cause, $from];
    }

    // Every reset and override expiry after the instant, once each per second and in order, since the readings and ceilings change only there.
    /**
     * @param array<string, WindowUse> $uses
     *
     * @return list<DateTimeImmutable>
     */
    private function changesAfter(array $uses, ActiveCeilingOverrides $overrides, DateTimeImmutable $at): array
    {
        $changes = [];
        $resets = array_map(fn (WindowUse $use, string $window): DateTimeImmutable => $this->resetOf($use, UsageWindow::from($window)), $uses, array_keys($uses));
        foreach ([...$resets, ...$overrides->expiries()] as $change) {
            if ($change > $at) {
                $second = $this->firstWholeSecondFrom($change);
                $changes[$second->getTimestamp()] = $second;
            }
        }

        ksort($changes);

        return array_values($changes);
    }

    // Rounded up, because a start decided at a whole second sees a change within that second only at the next one.
    private function firstWholeSecondFrom(DateTimeImmutable $change): DateTimeImmutable
    {
        $second = $change->setTimestamp($change->getTimestamp());

        return $second < $change ? $second->modify('+1 second') : $second;
    }

    /**
     * @param array<string, WindowUse> $uses
     */
    private function paceFreesFrom(array $uses, ActiveCeilingOverrides $overrides, DateTimeImmutable $from): ?DateTimeImmutable
    {
        $paced = $this->paceRelease($uses, $overrides, $from);

        return $paced instanceof DateTimeImmutable && !$this->holdingAt($uses, $overrides, $paced) instanceof UsageWindow ? $paced : null;
    }

    // The readings stand still until the next probe, so only the elapsed week moves the paced ceiling; the closed form is only a candidate, because its float rounding can miss the guard's own comparison by a second at an exact boundary, so the same comparison corrects it to the first free second.
    /**
     * @param array<string, WindowUse> $uses
     */
    private function paceRelease(array $uses, ActiveCeilingOverrides $overrides, DateTimeImmutable $from): ?DateTimeImmutable
    {
        $release = $this->closedFormPaceRelease($this->stillRunningAt($uses, $from), $overrides->under($this->ceilings, $from), $from);
        if (!$release instanceof DateTimeImmutable) {
            return null;
        }

        for ($step = 0; $step < self::PACE_CORRECTION_SECONDS && $this->holdingAt($uses, $overrides, $release) instanceof UsageWindow; ++$step) {
            $release = $release->modify('+1 second');
        }

        for ($step = 0; $step < self::PACE_CORRECTION_SECONDS && $release->modify('-1 second') > $from && !$this->holdingAt($uses, $overrides, $release->modify('-1 second')) instanceof UsageWindow; ++$step) {
            $release = $release->modify('-1 second');
        }

        return $release;
    }

    // A short window at its own ceiling is never freed by the pace, since the paced ceiling only ever drops below it.
    /**
     * @param array<string, WindowUse> $uses
     * @param array<string, float>     $ceilings
     */
    private function closedFormPaceRelease(array $uses, array $ceilings, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $short = $uses[UsageWindow::FiveHour->value] ?? null;
        $weekly = $uses[UsageWindow::Weekly->value] ?? null;
        $weekResetsAt = $weekly?->usage->resetsAt;
        if (!$short instanceof WindowUse || !$weekly instanceof WindowUse || !$weekResetsAt instanceof DateTimeImmutable) {
            return null;
        }

        $shortCeiling = $ceilings[UsageWindow::FiveHour->value];
        $weeklyCeiling = $ceilings[UsageWindow::Weekly->value];
        if ($short->usage->usedPercent >= $shortCeiling || $weeklyCeiling <= 0.0) {
            return null;
        }

        $neededShare = $short->usage->usedPercent * $weekly->usage->usedPercent / $shortCeiling / $weeklyCeiling;
        if ($neededShare >= 1.0) {
            return null;
        }

        $week = UsageWindow::Weekly->seconds();
        $elapsed = $week - ($weekResetsAt->getTimestamp() - $now->getTimestamp());
        $seconds = (int) floor($neededShare * $week - $elapsed - UsageWindow::FiveHour->seconds()) + 1;

        return $now->modify(sprintf('+%d seconds', max(1, $seconds)));
    }
}
