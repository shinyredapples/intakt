<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Closure;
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

    // One whole second for the whole decision, so a reading at its trust limit counts however long the decision takes.
    public function decide(Account $account, int $callsRunning): StartDecision
    {
        $at = $this->clock->now()->getTimestamp();
        $uses = $this->currentUsesOf($account, $at);

        return match (true) {
            $this->reachesCeiling($uses, 0.0, $at) => StartDecision::AtCeiling,
            0 === $callsRunning => StartDecision::Start,
            !$this->everyWindowReadWithin($uses, self::TRUSTED_FOR_SECONDS) => StartDecision::NoTrustedReading,
            !$this->everyWindowReadWithin($uses, self::PARALLEL_TRUSTED_FOR_SECONDS) => StartDecision::ReadingNotFreshEnough,
            $this->reachesCeiling($uses, self::PARALLEL_MARGIN, $at) => StartDecision::NoMarginForParallelStart,
            default => StartDecision::Start,
        };
    }

    // A reading older than the probe interval counts as unknown, and so does an account without a current reading; unlike decide(), an old reading at the ceiling leaves no account out, because an unknown account must stay eligible when no trusted one has room.
    public function roomOf(Account $account): AccountRoom
    {
        $at = $this->clock->now()->getTimestamp();
        $uses = $this->currentUsesOf($account, $at);
        $fresh = new CurrentUses(array_filter($uses->byWindow, static fn (WindowUse $use): bool => $use->ageInSeconds <= self::TRUSTED_FOR_SECONDS), $uses->pace);
        $trusted = [] !== $uses->byWindow && count($fresh->byWindow) === count($uses->byWindow);
        if ($this->reachesCeiling($fresh, 0.0, $at)) {
            $changes = $this->changesAfter($fresh, $at);
            $release = $this->firstAdmittedSecond($fresh, $at, $changes);
            $lastHeld = null === $release ? array_last($changes) ?? $at : $release - 1;

            return new AccountRoom($this->windowAtCeiling($fresh, 0.0, $lastHeld, true) ?? UsageWindow::FiveHour, null === $release ? null : $this->second($release), $trusted);
        }

        $known = array_filter(array_map(static fn (WindowUse $use): ?DateTimeImmutable => $use->usage->resetsAt, $uses->byWindow), static fn (?DateTimeImmutable $resetsAt): bool => $resetsAt instanceof DateTimeImmutable);
        usort($known, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return new AccountRoom(null, array_first($known), $trusted);
    }

    private function currentUsesOf(Account $account, int $at): CurrentUses
    {
        $uses = [];
        foreach (UsageWindow::cases() as $window) {
            $use = $this->measured->of($account, $window);
            if ($use instanceof WindowUse && $this->endOf($use, $window) > $at) {
                $uses[$window->value] = $use;
            }
        }

        $own = $this->datedWeeklyOf($account, $at);

        return new CurrentUses($uses, new WeekPace($this->poolWeeklies($account, $at), null === $own ? null : ['used' => $own['used'], 'resetsAt' => $own['resetsAt']], $this->ceilings[UsageWindow::Weekly->value]));
    }

    // A reset window starts empty, so its reading says nothing any more; without a reset time, one window's length is when it reset at the latest, though a forecast does not count on that and leaves its end unknown.
    private function endOf(WindowUse $use, UsageWindow $window, bool $forecast = false): ?int
    {
        $resetsAt = $use->usage->resetsAt;
        if ($resetsAt instanceof DateTimeImmutable) {
            return self::firstWholeSecondFrom($resetsAt);
        }

        return $forecast ? null : $use->takenAt->getTimestamp() + $window->seconds();
    }

    // A reset a fraction into a second has not happened at the start of that second.
    private static function firstWholeSecondFrom(DateTimeImmutable $moment): int
    {
        return $moment->getTimestamp() + ('000000' === $moment->format('u') ? 0 : 1);
    }

    // Only a reading that names its reset says how far an account is into its own week. Trust ends a fixed number of whole seconds after the reading was taken, the same instant for every decision and for the release search. A guard built without a pool paces its account alone.
    /**
     * @return list<array{used: float, resetsAt: int, trustedUntil: int}>
     */
    private function poolWeeklies(Account $account, int $at): array
    {
        return array_values(array_filter(array_map(fn (Account $member): ?array => $this->datedWeeklyOf($member, $at), $this->poolOf($account))));
    }

    /**
     * @return ?array{used: float, resetsAt: int, trustedUntil: int}
     */
    private function datedWeeklyOf(Account $account, int $at): ?array
    {
        $weekly = $this->measured->of($account, UsageWindow::Weekly);
        $resetsAt = $weekly?->usage->resetsAt;
        if (!$weekly instanceof WindowUse || !$resetsAt instanceof DateTimeImmutable || self::firstWholeSecondFrom($resetsAt) <= $at) {
            return null;
        }

        return ['used' => $weekly->usage->usedPercent, 'resetsAt' => self::firstWholeSecondFrom($resetsAt),'trustedUntil' => $weekly->takenAt->getTimestamp() + self::TRUSTED_FOR_SECONDS];
    }

    /**
     * @return list<Account>
     */
    private function poolOf(Account $account): array
    {
        $members = [$account->key() => $account];
        foreach ($this->pool instanceof EnabledAccounts ? array_merge(...array_map($this->pool->of(...), Provider::cases())) : [] as $member) {
            $members[$member->key()] = $member;
        }

        return array_values($members);
    }

    // The decision changes only where a window of the account resets, another week resets or a reading leaves trust.
    /**
     * @return list<int>
     */
    private function changesAfter(CurrentUses $uses, int $at): array
    {
        $changes = $uses->pace->changesAfter($at);
        foreach ($uses->byWindow as $window => $use) {
            $changes[] = $this->endOf($use, UsageWindow::from($window), true);
        }

        $changes = array_unique(array_filter($changes, static fn (?int $change): bool => null !== $change && $change > $at));
        sort($changes);

        return $changes;
    }

    // Between two changes the paced ceiling only rises, so each stretch is searched in turn; after the last one only a window without a known end can still hold, and then the release is unknown.
    /**
     * @param list<int> $changes
     */
    private function firstAdmittedSecond(CurrentUses $uses, int $at, array $changes): ?int
    {
        $held = fn (int $second): bool => $this->windowAtCeiling($uses, 0.0, $second, true) instanceof UsageWindow;
        $from = $at;
        foreach ($changes as $change) {
            $release = $this->firstFreeSecond($held, $from, $change);
            if (null !== $release) {
                return $release;
            }

            $from = $change;
        }

        return $held($from) ? null : $from;
    }

    private function second(int $timestamp): DateTimeImmutable
    {
        return $this->clock->now()->setTimestamp($timestamp);
    }

    // Within one stretch the hold can only lift, so the first second the same comparison as decide() admits is found by halving, because the pool's mean has no closed form.
    /**
     * @param Closure(int): bool $held
     */
    private function firstFreeSecond(Closure $held, int $from, int $until): ?int
    {
        if (!$held($from)) {
            return $from;
        }

        $low = $from;
        $high = $until - 1;
        if ($high <= $low || $held($high)) {
            return null;
        }

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            if ($held($middle)) {
                $low = $middle;

                continue;
            }

            $high = $middle;
        }

        return $high;
    }

    // Any age short of the reset counts here, because use only grows until the reset, so an old reading at the ceiling is still at it.
    private function reachesCeiling(CurrentUses $uses, float $margin, int $at): bool
    {
        return $this->windowAtCeiling($uses, $margin, $at) instanceof UsageWindow;
    }

    // The weekly window comes first, so it is the cause named when both hold the same second.
    private function windowAtCeiling(CurrentUses $uses, float $margin, int $at, bool $forecast = false): ?UsageWindow
    {
        return array_find([UsageWindow::Weekly, UsageWindow::FiveHour], function (UsageWindow $window) use ($uses, $margin, $at, $forecast): bool {
            $use = $uses->of($window);
            $end = $use instanceof WindowUse ? $this->endOf($use, $window, $forecast) : null;

            return $use instanceof WindowUse && (null === $end || $end > $at) && $use->usage->usedPercent >= $this->ceilingOf($window, $uses, $margin, $at);
        });
    }

    private function ceilingOf(UsageWindow $window, CurrentUses $uses, float $margin, int $at): float
    {
        return $this->ceilings[$window->value]
            |> (static fn (float $ceiling): float => UsageWindow::FiveHour === $window ? $uses->pace->allowed($ceiling, $at) : $ceiling)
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
