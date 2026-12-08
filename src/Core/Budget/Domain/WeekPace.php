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
     * @param list<array{used: float, resetsAt: DateTimeImmutable}> $weeklies the trusted weekly readings of the pool, each with a known reset
     */
    public function __construct(
        private array $weeklies,
        private float $weeklyCeiling,
    ) {
    }

    // The short window gets the share of its ceiling the pool's pace allows, so the week is not spent by day three.
    public function allowed(float $ceiling, DateTimeImmutable $at): float
    {
        if ([] === $this->weeklies) {
            return $ceiling;
        }

        $used = array_sum(array_map(static fn (array $weekly): float => $weekly['used'], $this->weeklies)) / count($this->weeklies);
        $pace = array_sum(array_map(fn (array $weekly): float => $this->paceOf($weekly['resetsAt'], $at), $this->weeklies)) / count($this->weeklies);
        if ($used - $pace <= self::THRESHOLD) {
            return $ceiling;
        }

        return $ceiling * $pace / $used;
    }

    // The pace counts the current five-hour window as already spent, so a week that just reset is not throttled by its first calls.
    private function paceOf(DateTimeImmutable $resetsAt, DateTimeImmutable $at): float
    {
        $week = UsageWindow::Weekly->seconds();
        $elapsed = $week - ($resetsAt->getTimestamp() - $at->getTimestamp());

        return $this->weeklyCeiling * min(1.0, max(0, $elapsed + UsageWindow::FiveHour->seconds()) / $week);
    }
}
