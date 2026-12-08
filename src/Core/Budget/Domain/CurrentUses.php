<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowUse;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Kept together because every ceiling of an account is judged against the pool's pace of the same moment.
#[Exclude]
final readonly class CurrentUses
{
    // An end is the whole second the window resets, null when that is not known, because a forecast does not count on a window without a reset time to reset.
    /**
     * @param array<string, WindowUse> $byWindow
     * @param array<string, ?int>      $ends
     * @param array<string, float>     $ceilings
     */
    public function __construct(
        public array $byWindow,
        private array $ends,
        private WeekPace $pace,
        private array $ceilings,
    ) {
    }

    /**
     * @param array<string, WindowUse> $byWindow
     * @param array<string, ?int>      $ends
     */
    public function withWindows(array $byWindow, array $ends): self
    {
        return new self($byWindow, $ends, $this->pace, $this->ceilings);
    }

    public function of(UsageWindow $window): ?WindowUse
    {
        return $this->byWindow[$window->value] ?? null;
    }

    // The weekly window comes first, so it is the cause named when both hold the same second; a window whose end is not known holds on, because nothing says it has reset.
    public function windowAtCeiling(float $margin, int $at): ?UsageWindow
    {
        return array_find([UsageWindow::Weekly, UsageWindow::FiveHour], fn (UsageWindow $window): bool => $this->of($window) instanceof WindowUse
            && ($this->ends[$window->value] ?? PHP_INT_MAX) > $at
            && $this->of($window)->usage->usedPercent >= $this->ceilingOf($window, $margin, $at));
    }

    // Only these seconds split the release search, because the decision changes only where a window of the account resets, another week resets or a reading leaves trust.
    /**
     * @return list<int>
     */
    public function changesAfter(int $at): array
    {
        $changes = array_unique([...array_filter($this->ends, static fn (?int $end): bool => null !== $end && $end > $at), ...$this->pace->changesAfter($at)]);
        sort($changes);

        return $changes;
    }

    private function ceilingOf(UsageWindow $window, float $margin, int $at): float
    {
        return $this->ceilings[$window->value]
            |> (fn (float $ceiling): float => UsageWindow::FiveHour === $window ? $this->pace->allowed($ceiling, $at) : $ceiling)
            |> (static fn (float $ceiling): float => $ceiling - $margin);
    }
}
