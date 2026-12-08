<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Budget\Contract\UsageWindow;

// The pace of the whole pool: one account behind its pace offsets one ahead only by the size of its gap, so only the mean decides.
final readonly class WeekPace
{
    // Percentage points the pool's mean may run ahead of its pace before the lane slows; zero keeps the rule "ahead of pace" the guard always had.
    public const float THRESHOLD = 0.0;

    /**
     * @param list<array{used: float, resetsAt: int, trustedUntil: int}> $weeklies
     * @param ?array{used: float, resetsAt: int, trustedUntil: int}      $own
     */
    public function __construct(
        private array $weeklies,
        private ?array $own,
        private float $weeklyCeiling,
    ) {
    }

    // The short window gets the share of its ceiling the pool's pace allows, so the week is not spent by day three.
    public function allowed(float $ceiling, int $at): float
    {
        $counted = $this->countedAt($at);
        if ([] === $counted) {
            return $ceiling;
        }

        $used = array_sum(array_map(static fn (array $weekly): float => $weekly['used'], $counted)) / count($counted);
        $pace = array_sum(array_map(fn (array $weekly): float => $this->paceOf($weekly['resetsAt'], $at), $counted)) / count($counted);
        if ($used - $pace <= self::THRESHOLD) {
            return $ceiling;
        }

        return $ceiling * $pace / $used;
    }

    // Between two of these seconds the counted readings stay the same, so only their weeks advance and the allowed ceiling only rises.
    /**
     * @return list<int>
     */
    public function changesAfter(int $at): array
    {
        $changes = [];
        foreach ($this->weeklies as $weekly) {
            $changes[] = $weekly['resetsAt'];
            $changes[] = $weekly['trustedUntil'] + 1;
        }

        if (null !== $this->own) {
            $changes[] = $this->own['resetsAt'];
        }

        return array_values(array_filter(array_unique($changes), static fn (int $change): bool => $change > $at));
    }

    // A stale reading is only a lower bound of use, which in a mean could pull an ahead pool behind; with no trusted reading the account is paced alone on its own reading, because a lower bound can show it ahead but never behind.
    /**
     * @return list<array{used: float, resetsAt: int, trustedUntil: int}>
     */
    private function countedAt(int $at): array
    {
        $trusted = array_values(array_filter($this->weeklies, static fn (array $weekly): bool => $weekly['resetsAt'] > $at && $at <= $weekly['trustedUntil']));
        if ([] !== $trusted || null === $this->own || $this->own['resetsAt'] <= $at) {
            return $trusted;
        }

        return [$this->own];
    }

    // The pace counts the current five-hour window as already spent, so a week that just reset is not throttled by its first calls.
    private function paceOf(int $resetsAt, int $at): float
    {
        $week = UsageWindow::Weekly->seconds();
        $elapsed = $week - ($resetsAt - $at);

        return $this->weeklyCeiling * min(1.0, max(0, $elapsed + UsageWindow::FiveHour->seconds()) / $week);
    }
}
