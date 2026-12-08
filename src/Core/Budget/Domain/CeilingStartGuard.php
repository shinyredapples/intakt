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
            !$this->everyWindowReadWithin($uses, self::TRUSTED_FOR_SECONDS, $at) => StartDecision::NoTrustedReading,
            !$this->everyWindowReadWithin($uses, self::PARALLEL_TRUSTED_FOR_SECONDS, $at) => StartDecision::ReadingNotFreshEnough,
            $uses->windowAtCeiling(self::PARALLEL_MARGIN, $at) instanceof UsageWindow => StartDecision::NoMarginForParallelStart,
            default => StartDecision::Start,
        };
    }

    // A reading older than the probe interval counts as unknown, and so does an account without a current reading; unlike decide(), an old reading at the ceiling alone leaves no account out, because an unknown account must stay eligible when no trusted one has room. Once a trusted reading holds the account, the release is searched over every window decide() counts, old ones included, so the reported second is one decide() admits.
    public function roomOf(Account $account): AccountRoom
    {
        $at = $this->clock->now()->getTimestamp();
        $uses = $this->currentUsesOf($account, $at);
        $fresh = array_filter($uses->byWindow, fn (WindowUse $use): bool => $this->readWithin($use, self::TRUSTED_FOR_SECONDS, $at));
        $trusted = [] !== $uses->byWindow && count($fresh) === count($uses->byWindow);
        if ($uses->withWindows($fresh)->windowAtCeiling(0.0, $at) instanceof UsageWindow) {
            $release = $this->firstAdmittedSecond($uses, $at, $uses->changesAfter($at));

            return new AccountRoom($uses->windowAtCeiling(0.0, $release - 1), $this->second($release), $trusted);
        }

        $known = array_filter(array_map(static fn (WindowUse $use): ?DateTimeImmutable => $use->usage->resetsAt, $uses->byWindow), static fn (?DateTimeImmutable $resetsAt): bool => $resetsAt instanceof DateTimeImmutable);
        usort($known, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return new AccountRoom(null, array_first($known), $trusted);
    }

    // A reset window starts empty, so its reading says nothing any more and is left out. Each window of the account is read once, because the store answers every read separately and a reading recorded between two reads would split one decision across two states.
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

        $own = $this->datedWeekly($uses[UsageWindow::Weekly->value] ?? null, $at);
        $pace = new WeekPace($this->poolWeeklies($account, $own, $at), $own, $this->ceilings[UsageWindow::Weekly->value]);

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

    // The account's own week enters as the reading the ceiling check already used, so only the other accounts are looked up here; a guard built without a pool has none and paces its account alone.
    /**
     * @param ?array{used: float, resetsAt: int, trustedUntil: int} $own
     *
     * @return list<array{used: float, resetsAt: int, trustedUntil: int}>
     */
    private function poolWeeklies(Account $account, ?array $own, int $at): array
    {
        $others = array_map(fn (Account $member): ?array => $this->datedWeekly($this->measured->of($member, UsageWindow::Weekly), $at), $this->othersOf($account));

        return array_values(array_filter([$own, ...$others]));
    }

    // Only a reading that names its reset says how far an account is into its own week; its trust ends at a whole second fixed by when it was taken, so every decision and the release search use the same instant.
    /**
     * @return ?array{used: float, resetsAt: int, trustedUntil: int}
     */
    private function datedWeekly(?WindowUse $weekly, int $at): ?array
    {
        $resetsAt = $weekly instanceof WindowUse ? $this->knownEndOf($weekly) : null;
        if (!$weekly instanceof WindowUse || null === $resetsAt || $resetsAt <= $at) {
            return null;
        }

        return ['used' => $weekly->usage->usedPercent, 'resetsAt' => $resetsAt, 'trustedUntil' => $weekly->takenAt->getTimestamp() + self::TRUSTED_FOR_SECONDS];
    }

    /**
     * @return list<Account>
     */
    private function othersOf(Account $account): array
    {
        $members = [];
        foreach ($this->pool instanceof EnabledAccounts ? array_merge(...array_map($this->pool->of(...), Provider::cases())) : [] as $member) {
            $members[$member->key()] = $member;
        }

        unset($members[$account->key()]);

        return array_values($members);
    }

    // Between two changes the paced ceiling only rises, so each stretch is searched in turn; the last change is the end of the account's last window, because every window ends at its reset or after its length, so nothing holds from there.
    /**
     * @param list<int> $changes
     */
    private function firstAdmittedSecond(CurrentUses $uses, int $at, array $changes): int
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

        return $from;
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

    private function everyWindowReadWithin(CurrentUses $uses, int $seconds, int $at): bool
    {
        foreach (UsageWindow::cases() as $window) {
            $use = $uses->of($window);
            if (!$use instanceof WindowUse || !$this->readWithin($use, $seconds, $at)) {
                return false;
            }
        }

        return true;
    }

    // Counted from the second the reading was taken, not from the age the store worked out, because the store reads the clock again and a decision must not age its readings while it runs.
    private function readWithin(WindowUse $use, int $seconds, int $at): bool
    {
        return $at <= $use->takenAt->getTimestamp() + $seconds;
    }
}
