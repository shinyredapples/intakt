<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\UsageWindow;

// The pace of the whole pool: one account ahead while another is behind does not slow the lane, so only the mean decides.
final readonly class WeekPace
{
    // Percentage points the pool's mean may run ahead of its pace before the lane slows; zero keeps the rule "ahead of pace" the guard always had.
    public const float THRESHOLD = 0.0;

    /**
     * @param list<array{used: float, resetsAt: DateTimeImmutable, trustedUntil: ?DateTimeImmutable}> $weeklies a null trustedUntil counts the reading until its reset
     */
    public function __construct(
        private array $weeklies,
        private float $weeklyCeiling,
    ) {
    }

    // The short window gets the share of its ceiling the pool's pace allows, so the week is not spent by day three.
    public function allowed(float $ceiling, DateTimeImmutable $at): float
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

    // Between two of these seconds the counted accounts stay the same, so only their weeks advance and the allowed ceiling only rises.
    /**
     * @return list<int>
     */
    public function changesAfter(DateTimeImmutable $at): array
    {
        $changes = [];
        foreach ($this->weeklies as $weekly) {
            $changes[] = $weekly['resetsAt']->getTimestamp();
            if ($weekly['trustedUntil'] instanceof DateTimeImmutable) {
                $changes[] = $weekly['trustedUntil']->getTimestamp() + 1;
            }
        }

        $changes = array_unique(array_filter($changes, static fn (int $change): bool => $change > $at->getTimestamp()));
        sort($changes);

        return $changes;
    }

    /**
     * @return list<array{used: float, resetsAt: DateTimeImmutable, trustedUntil: ?DateTimeImmutable}>
     */
    private function countedAt(DateTimeImmutable $at): array
    {
        return array_values(array_filter($this->weeklies, static fn (array $weekly): bool => $weekly['resetsAt'] > $at && (!$weekly['trustedUntil'] instanceof DateTimeImmutable || $at <= $weekly['trustedUntil'])));
    }

    // The pace counts the current five-hour window as already spent, so a week that just reset is not throttled by its first calls.
    private function paceOf(DateTimeImmutable $resetsAt, DateTimeImmutable $at): float
    {
        $week = UsageWindow::Weekly->seconds();
        $elapsed = $week - ($resetsAt->getTimestamp() - $at->getTimestamp());

        return $this->weeklyCeiling * min(1.0, max(0, $elapsed + UsageWindow::FiveHour->seconds()) / $week);
    }
}
