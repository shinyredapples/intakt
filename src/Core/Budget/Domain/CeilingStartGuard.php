<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EnabledAccounts;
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

    private PoolPace $pace;

    /**
     * @param array<string, float> $ceilings
     */
    public function __construct(
        private MeasuredUse $measured,
        private ClockInterface $clock,
        private array $ceilings,
        private CeilingOverrides $overrides = new NoCeilingOverrides(),
        // Null paces each account on its own week, because a caller built without the configured accounts has no pool to read.
        ?EnabledAccounts $pool = null,
    ) {
        $this->pace = new PoolPace($measured, $overrides, $pool, $ceilings);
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

    // A reading older than the probe interval counts as unknown, and so does an account without a current reading; unlike decide(), an old reading at the ceiling leaves no account out, because an unknown account must stay eligible when no trusted one has room. Once a trusted reading holds the account, every reading still running sets the release, because decide() refuses a start on any of them, old or not. The release is searched from $notBefore on, the end of the account's cooldown, because a pooled hold can lift and come back before the cooldown ends, or start while it runs.
    public function roomOf(Account $account, ?DateTimeImmutable $notBefore = null): AccountRoom
    {
        $at = $this->clock->now();
        $readings = $this->readingsOf($account, $at);
        $uses = $readings->uses;
        $fresh = array_filter($uses, static fn (WindowUse $use): bool => $use->trustedAt($at, self::TRUSTED_FOR_SECONDS));
        $trusted = [] !== $uses && count($fresh) === count($uses);
        $from = $this->searchStartOf($at, $notBefore);
        $holding = $this->trustedHoldAt($readings, $at) ?? ($from > $at ? $this->trustedHoldAt($readings, $from) : null);
        if ($holding instanceof UsageWindow) {
            [$cause, $release] = $this->holdOf($readings, $holding, $from);

            return new AccountRoom($cause, $release, $trusted);
        }

        $known = array_filter(array_map(static fn (WindowUse $use): ?DateTimeImmutable => $use->usage->resetsAt, $uses), static fn (?DateTimeImmutable $resetsAt): bool => $resetsAt instanceof DateTimeImmutable);
        usort($known, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return new AccountRoom(null, array_first($known), $trusted);
    }

    // Both sides judged on one read at the placement instant, so only the override tells them apart; a solo start, because a ceiling, not a running call, is what an override lifts.
    public function relievedBy(CeilingOverrideRecord $override): bool
    {
        $at = $override->placedAt;
        $readings = $this->readingsOf(new Account($override->provider, $override->account), $at);
        $proposed = new DecisionReadings($readings->uses, $readings->overrides->withNewest($override), $readings->peers);

        return $this->holdingAt($readings, $at) instanceof UsageWindow && !$this->holdingAt($proposed, $at) instanceof UsageWindow;
    }

    private function readingsOf(Account $account, DateTimeImmutable $at): DecisionReadings
    {
        return new DecisionReadings($this->currentUsesOf($account, $at), $this->overrides->activeFor($account, $at), $this->pace->peersOf($account, $at));
    }

    /**
     * @return array<string, WindowUse>
     */
    private function currentUsesOf(Account $account, DateTimeImmutable $at): array
    {
        $uses = [];
        foreach (UsageWindow::cases() as $window) {
            $use = UsageWindow::Weekly === $window ? $this->measured->asOf($account, $window, $at) : $this->measured->of($account, $window, $at);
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
     * @return array<string, float>
     */
    private function limitsAt(DecisionReadings $readings, DateTimeImmutable $at): array
    {
        $ceilings = $readings->overrides->under($this->ceilings, $at);

        return [...$ceilings, UsageWindow::FiveHour->value => $this->pace->shortCeiling($ceilings, $readings->withUses($this->stillRunningAt($readings->uses, $at)), $at)];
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
            if (null === $use || !$use->trustedAt($at, $seconds)) {
                return false;
            }
        }

        return true;
    }

    // The decision's own second, or the first whole second of a later cooldown end, because the account starts again only once both allow it.
    private function searchStartOf(DateTimeImmutable $at, ?DateTimeImmutable $notBefore): DateTimeImmutable
    {
        $now = $at->setTimestamp($at->getTimestamp());

        return $notBefore instanceof DateTimeImmutable && $notBefore > $now ? $this->firstWholeSecondFrom($notBefore) : $now;
    }

    // Only a window whose reading is trusted at that second can hold the account in the ranking, but its ceiling is paced on every reading still running, as decide() paces it, so an old weekly reading of the account still sets the pace when no reading in the pool is trusted; an account free now is also judged at its cooldown end, because a peer's reading can leave its trust or reset before then.
    private function trustedHoldAt(DecisionReadings $readings, DateTimeImmutable $at): ?UsageWindow
    {
        $trusted = array_filter($this->stillRunningAt($readings->uses, $at), static fn (WindowUse $use): bool => $use->trustedAt($at, self::TRUSTED_FOR_SECONDS));

        return $this->windowAtCeiling($trusted, $this->limitsAt($readings, $at), 0.0);
    }

    // The release is the first whole second at which a solo start is admitted, since a start is decided at the second the clock shows, found in one walk over every instant the decision can change at: the account's own resets and override expiries, another account's weekly reset or override expiry, and a weekly reading leaving its trust; the window holding the account in the last stretch is the cause.
    /**
     * @return array{UsageWindow, DateTimeImmutable}
     */
    private function holdOf(DecisionReadings $readings, UsageWindow $cause, DateTimeImmutable $from): array
    {
        foreach ($this->changesAfter($readings, $from) as $change) {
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

    // Every instant after $at at which a reading, a ceiling or the set of trusted weekly readings changes, once each per second and in order, because the decision can change only there.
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
            ...array_map(fn (WindowUse $use): DateTimeImmutable => $at->setTimestamp($use->trustEndsAt(self::TRUSTED_FOR_SECONDS) + 1), $weeks),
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

    private function holdingAt(DecisionReadings $readings, DateTimeImmutable $at): ?UsageWindow
    {
        return $this->windowAtCeiling($this->stillRunningAt($readings->uses, $at), $this->limitsAt($readings, $at), 0.0);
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
