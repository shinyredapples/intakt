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
        private CeilingOverrides $overrides = new NoCeilingOverrides(),
        // Null paces each account on its own week, for a caller that knows no pool.
        private ?EnabledAccounts $pool = null,
    ) {
    }

    // One clock read per decision, because a reset and an override expiry in the same second must be judged at the same instant.
    public function decide(Account $account, int $callsRunning): StartDecision
    {
        $at = $this->clock->now();
        $readings = $this->readingsOf($account, $at);
        $uses = $readings->uses;
        $limits = $this->limitsAt($readings, $at);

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
        $readings = $this->readingsOf($account, $at);
        $uses = $readings->uses;
        $fresh = array_filter($uses, fn (WindowUse $use): bool => $this->trustedAt($use, $at, self::TRUSTED_FOR_SECONDS));
        $trusted = [] !== $uses && count($fresh) === count($uses);
        if ($this->holdingAt($readings->withUses($fresh), $at) instanceof UsageWindow) {
            [$holding, $release] = $this->holdOf($readings, $at);

            return new AccountRoom($holding, $release, $trusted);
        }

        $known = array_filter(array_map(static fn (WindowUse $use): ?DateTimeImmutable => $use->usage->resetsAt, $uses), static fn (?DateTimeImmutable $resetsAt): bool => $resetsAt instanceof DateTimeImmutable);
        usort($known, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return new AccountRoom(null, array_first($known), $trusted);
    }

    private function readingsOf(Account $account, DateTimeImmutable $at): DecisionReadings
    {
        return new DecisionReadings($this->currentUsesOf($account, $at), $this->overrides->activeFor($account, $at), $this->peersOf($account, $at));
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

    // The other enabled accounts of every provider, each with its weekly reading and its owner's overrides, because the pace of the week is the pool's; a weekly reading without a named reset gives no pace and is left out.
    /**
     * @return list<array{use: WindowUse, overrides: ActiveCeilingOverrides}>
     */
    private function peersOf(Account $account, DateTimeImmutable $at): array
    {
        $peers = [];
        foreach (Provider::cases() as $provider) {
            foreach ($this->pool?->of($provider) ?? [] as $peer) {
                $use = $peer->key() === $account->key() ? null : $this->measured->of($peer, UsageWindow::Weekly, $at);
                if ($use instanceof WindowUse && $use->usage->resetsAt instanceof DateTimeImmutable && $use->usage->resetsAt > $at) {
                    $peers[$peer->key()] = ['use' => $use, 'overrides' => $this->overrides->activeFor($peer, $at)];
                }
            }
        }

        return array_values($peers);
    }

    // The owner's override in force at that instant replaces the configured ceiling of its window, and the weekly one also sets the pace, so the short window is paced by the week the owner allows.
    /**
     * @return array<string, float>
     */
    private function limitsAt(DecisionReadings $readings, DateTimeImmutable $at): array
    {
        $ceilings = $readings->overrides->under($this->ceilings, $at);

        return [...$ceilings, UsageWindow::FiveHour->value => $this->pacedByWeek($ceilings, $readings->withUses($this->stillRunningAt($readings->uses, $at)), $at)];
    }

    // Ahead of the pool's weekly pace the short window gets the share of its ceiling the pace allows, so the week is not spent by day three; the share is the summed pace over the summed use, so an account behind its pace offsets one ahead only by the size of its gap.
    /**
     * @param array<string, float> $ceilings
     */
    private function pacedByWeek(array $ceilings, DecisionReadings $readings, DateTimeImmutable $at): float
    {
        $ceiling = $ceilings[UsageWindow::FiveHour->value];
        $weeks = $this->pacedWeeksAt($readings, $ceilings[UsageWindow::Weekly->value], $at);
        $pace = array_sum(array_column($weeks, 'pace'));
        $used = array_sum(array_column($weeks, 'used'));
        if ($used <= $pace) {
            return $ceiling;
        }

        return $ceiling * $pace / $used;
    }

    // Only trusted readings enter the mean, because an old reading is a lower bound on use and could pull the pool behind its pace; with none trusted the account is paced alone on its own reading, since a lower bound can show it ahead but never behind.
    /**
     * @return list<array{pace: float, used: float}>
     */
    private function pacedWeeksAt(DecisionReadings $readings, float $weeklyCeiling, DateTimeImmutable $at): array
    {
        $own = $readings->uses[UsageWindow::Weekly->value] ?? null;
        $ownWeek = $own instanceof WindowUse ? [['use' => $own, 'ceiling' => $weeklyCeiling]] : [];
        $peerWeeks = array_map(fn (array $peer): array => ['use' => $peer['use'], 'ceiling' => $peer['overrides']->under($this->ceilings, $at)[UsageWindow::Weekly->value]], $readings->peers);
        $trusted = array_filter([...$ownWeek, ...$peerWeeks], fn (array $week): bool => $week['use']->usage->resetsAt > $at && $this->trustedAt($week['use'], $at, self::TRUSTED_FOR_SECONDS));
        $weeks = [];
        foreach ([] === $trusted ? $ownWeek : $trusted as $week) {
            $pace = $this->weeklyPace($week['ceiling'], $week['use'], $at);
            if (null !== $pace) {
                $weeks[] = ['pace' => $pace, 'used' => $week['use']->usage->usedPercent];
            }
        }

        return $weeks;
    }

    // The pace counts the current five-hour window as already spent, so a week that just reset is not throttled by its first calls.
    private function weeklyPace(float $weeklyCeiling, WindowUse $weekly, DateTimeImmutable $at): ?float
    {
        $resetsAt = $weekly->usage->resetsAt;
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
        return $at->getTimestamp() <= $this->trustEndOf($use, $seconds);
    }

    private function trustEndOf(WindowUse $use, int $seconds): int
    {
        return $use->takenAt->getTimestamp() + $seconds;
    }

    private function holdingAt(DecisionReadings $readings, DateTimeImmutable $at): ?UsageWindow
    {
        return $this->windowAtCeiling($this->stillRunningAt($readings->uses, $at), $this->limitsAt($readings, $at), 0.0);
    }

    // The release is the first whole second at which a solo start is admitted, since a start is decided at the second the clock shows, found in one walk over every instant the decision can change at: the account's own resets and override expiries, another account's weekly reset or override expiry, and a weekly reading leaving its trust; the window holding the account in the last stretch is the cause.
    /**
     * @return array{?UsageWindow, DateTimeImmutable}
     */
    private function holdOf(DecisionReadings $readings, DateTimeImmutable $at): array
    {
        $cause = null;
        $from = $at->setTimestamp($at->getTimestamp());
        foreach ($this->changesAfter($readings, $at) as $change) {
            $holding = $this->holdingAt($readings, $from);
            if (!$holding instanceof UsageWindow) {
                return [$cause, $from];
            }

            $cause = $holding;
            $freed = $this->firstFreeSecondBefore($readings, $from, $change);
            if ($freed instanceof DateTimeImmutable) {
                return [$cause, $freed];
            }

            $from = $change;
        }

        return [$cause, $from];
    }

    // Every instant after $at at which a reading, a ceiling or the set of trusted weekly readings changes, once each per second and in order.
    /**
     * @return list<DateTimeImmutable>
     */
    private function changesAfter(DecisionReadings $readings, DateTimeImmutable $at): array
    {
        $weeks = array_column($readings->peers, 'use');
        if (isset($readings->uses[UsageWindow::Weekly->value])) {
            $weeks[] = $readings->uses[UsageWindow::Weekly->value];
        }

        $instants = [
            ...array_map(fn (WindowUse $use, string $window): DateTimeImmutable => $this->resetOf($use, UsageWindow::from($window)), $readings->uses, array_keys($readings->uses)),
            ...$readings->overrides->expiries(),
            ...array_map(fn (WindowUse $use): DateTimeImmutable => $this->resetOf($use, UsageWindow::Weekly), array_column($readings->peers, 'use')),
            ...array_merge([], ...array_map(static fn (array $peer): array => $peer['overrides']->expiries(), $readings->peers)),
            // The first second past the trust end, because a reading exactly at it still counts.
            ...array_map(fn (WindowUse $use): DateTimeImmutable => $at->setTimestamp($this->trustEndOf($use, self::TRUSTED_FOR_SECONDS) + 1), $weeks),
        ];

        $changes = [];
        foreach ($instants as $change) {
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

    // Between two changes the readings, the ceilings and the trusted set stand still and every pace only rises, so the paced ceiling only rises and a hold, once lifted, stays lifted: the first free second is found by halving, in about twenty steps for a week.
    private function firstFreeSecondBefore(DecisionReadings $readings, DateTimeImmutable $from, DateTimeImmutable $change): ?DateTimeImmutable
    {
        $held = $from->getTimestamp();
        $free = $change->getTimestamp() - 1;
        if ($free <= $held || $this->holdingAt($readings, $from->setTimestamp($free)) instanceof UsageWindow) {
            return null;
        }

        while ($free - $held > 1) {
            $middle = intdiv($held + $free, 2);
            if ($this->holdingAt($readings, $from->setTimestamp($middle)) instanceof UsageWindow) {
                $held = $middle;
            } else {
                $free = $middle;
            }
        }

        return $from->setTimestamp($free);
    }
}
