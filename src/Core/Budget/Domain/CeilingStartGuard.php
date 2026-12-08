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
            $uses->windowAtCeiling(0.0, $at) instanceof UsageWindow => StartDecision::AtCeiling,
            0 === $callsRunning => StartDecision::Start,
            !$this->everyWindowReadWithin($uses, self::TRUSTED_FOR_SECONDS) => StartDecision::NoTrustedReading,
            !$this->everyWindowReadWithin($uses, self::PARALLEL_TRUSTED_FOR_SECONDS) => StartDecision::ReadingNotFreshEnough,
            $uses->windowAtCeiling(self::PARALLEL_MARGIN, $at) instanceof UsageWindow => StartDecision::NoMarginForParallelStart,
            default => StartDecision::Start,
        };
    }

    // A reading older than the probe interval counts as unknown, and so does an account without a current reading; unlike decide(), an old reading at the ceiling leaves no account out, because an unknown account must stay eligible when no trusted one has room. A window without a reset time keeps an unknown end here, because the ranking sorts such an account after every one with a known end.
    public function roomOf(Account $account): AccountRoom
    {
        $at = $this->clock->now()->getTimestamp();
        $uses = $this->currentUsesOf($account, $at);
        $fresh = array_filter($uses->byWindow, static fn (WindowUse $use): bool => $use->ageInSeconds <= self::TRUSTED_FOR_SECONDS);
        $forecast = $uses->withWindows($fresh, array_map($this->knownEndOf(...), $fresh));
        $trusted = [] !== $uses->byWindow && count($fresh) === count($uses->byWindow);
        if ($forecast->windowAtCeiling(0.0, $at) instanceof UsageWindow) {
            $changes = $forecast->changesAfter($at);
            $release = $this->firstAdmittedSecond($forecast, $at, $changes);

            return new AccountRoom($forecast->windowAtCeiling(0.0, null === $release ? array_last($changes) ?? $at : $release - 1), null === $release ? null : $this->second($release), $trusted);
        }

        $known = array_filter(array_map(static fn (WindowUse $use): ?DateTimeImmutable => $use->usage->resetsAt, $uses->byWindow), static fn (?DateTimeImmutable $resetsAt): bool => $resetsAt instanceof DateTimeImmutable);
        usort($known, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return new AccountRoom(null, array_first($known), $trusted);
    }

    // A reset window starts empty, so its reading says nothing any more and is left out.
    private function currentUsesOf(Account $account, int $at): CurrentUses
    {
        $uses = [];
        $ends = [];
        foreach (UsageWindow::cases() as $window) {
            $use = $this->measured->of($account, $window);
            $end = $use instanceof WindowUse ? $this->endOf($use, $window) : $at;
            if ($use instanceof WindowUse && $end > $at) {
                $uses[$window->value] = $use;
                $ends[$window->value] = $end;
            }
        }

        $pace = new WeekPace($this->poolWeeklies($account, $at), $this->datedWeeklyOf($account, $at), $this->ceilings[UsageWindow::Weekly->value]);

        return new CurrentUses($uses, $ends, $pace, $this->ceilings);
    }

    // Without a reset time, one window's length is when it reset at the latest, because a window never runs longer.
    private function endOf(WindowUse $use, UsageWindow $window): int
    {
        return $this->knownEndOf($use) ?? $use->takenAt->getTimestamp() + $window->seconds();
    }

    // Rounded up, because a reset a fraction into a second has not happened at the start of that second.
    private function knownEndOf(WindowUse $use): ?int
    {
        $resetsAt = $use->usage->resetsAt;

        return $resetsAt instanceof DateTimeImmutable ? $resetsAt->getTimestamp() + ('000000' === $resetsAt->format('u') ? 0 : 1) : null;
    }

    // Only the pool's readings are averaged, because a guard built without a pool paces its account alone.
    /**
     * @return list<array{used: float, resetsAt: int, trustedUntil: int}>
     */
    private function poolWeeklies(Account $account, int $at): array
    {
        return array_values(array_filter(array_map(fn (Account $member): ?array => $this->datedWeeklyOf($member, $at), $this->poolOf($account))));
    }

    // Only a reading that names its reset says how far an account is into its own week; its trust ends at a whole second fixed by when it was taken, so every decision and the release search use the same instant.
    /**
     * @return ?array{used: float, resetsAt: int, trustedUntil: int}
     */
    private function datedWeeklyOf(Account $account, int $at): ?array
    {
        $weekly = $this->measured->of($account, UsageWindow::Weekly);
        $resetsAt = $weekly instanceof WindowUse ? $this->knownEndOf($weekly) : null;
        if (!$weekly instanceof WindowUse || null === $resetsAt || $resetsAt <= $at) {
            return null;
        }

        return ['used' => $weekly->usage->usedPercent, 'resetsAt' => $resetsAt, 'trustedUntil' => $weekly->takenAt->getTimestamp() + self::TRUSTED_FOR_SECONDS];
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

    // Between two changes the paced ceiling only rises, so each stretch is searched in turn; after the last one only a window without a known end can still hold, and then the release is unknown.
    /**
     * @param list<int> $changes
     */
    private function firstAdmittedSecond(CurrentUses $uses, int $at, array $changes): ?int
    {
        $held = static fn (int $second): bool => $uses->windowAtCeiling(0.0, $second) instanceof UsageWindow;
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

    private function second(int $timestamp): DateTimeImmutable
    {
        return $this->clock->now()->setTimestamp($timestamp);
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
