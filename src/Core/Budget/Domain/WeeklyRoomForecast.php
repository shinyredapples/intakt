<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\WindowUse;
use Symfony\Component\Clock\ClockInterface;

// The rate is measured from the week's first stored reading to its latest, so one probe a minute after another cannot swing it; the room is counted against the vendor's whole week, since the owner's ceiling is the start guard's to apply.
final readonly class WeeklyRoomForecast
{
    // A vendor restates a reset by a few seconds between reads, because the week is the same while its reset only drifts, whereas a restart of it moves the reset by days.
    public const int SAME_RESET_WITHIN_SECONDS = 3600;

    private const float WHOLE_WEEK_PERCENT = 100.0;

    public function __construct(
        private MeasuredUse $measuredUse,
        private ClockInterface $clock,
    ) {
    }

    // Null rather than a guess while no trusted reading or no measured rate tells the room, because no reading is not a free pass (design 06).
    public function roomAtResetOf(Account $account): ?float
    {
        $readings = $this->measuredUse->weeklyReadingsOf($account);
        $latest = array_last($readings);
        if (!$latest instanceof WindowUse || $latest->ageInSeconds > CeilingStartGuard::TRUSTED_FOR_SECONDS) {
            return null;
        }

        // A reading at or past its reset is no forecast, because it describes a week that is over.
        $resetsAt = $latest->usage->resetsAt;
        if (!$resetsAt instanceof DateTimeImmutable || $resetsAt <= $this->clock->now()) {
            return null;
        }

        $first = $this->firstOfTheWeekOf($latest, $readings);
        $ratePerSecond = $first instanceof WindowUse ? $this->ratePerSecond($first, $latest) : null;
        if (null === $ratePerSecond) {
            return null;
        }

        $projected = $latest->usage->usedPercent + $ratePerSecond * ($resetsAt->getTimestamp() - $latest->takenAt->getTimestamp());

        return max(0.0, self::WHOLE_WEEK_PERCENT - $projected);
    }

    /**
     * @param list<WindowUse> $readings
     */
    private function firstOfTheWeekOf(WindowUse $latest, array $readings): ?WindowUse
    {
        // The reset must still be ahead of the latest reading, because a reset that had passed by then ended its week, however close it is to the latest reset.
        return array_find(
            $readings,
            static fn (WindowUse $reading): bool => $reading->takenAt < $latest->takenAt
                && $reading->usage->resetsAt instanceof DateTimeImmutable
                && $latest->usage->resetsAt instanceof DateTimeImmutable
                && $reading->usage->resetsAt > $latest->takenAt
                && abs($reading->usage->resetsAt->getTimestamp() - $latest->usage->resetsAt->getTimestamp()) <= self::SAME_RESET_WITHIN_SECONDS,
        );
    }

    // Use only grows within a week, so a lower latest reading is a wrong one, not a measured rate.
    private function ratePerSecond(WindowUse $first, WindowUse $latest): ?float
    {
        $used = $latest->usage->usedPercent - $first->usage->usedPercent;
        $seconds = $latest->takenAt->getTimestamp() - $first->takenAt->getTimestamp();
        if ($used < 0 || $seconds <= 0) {
            return null;
        }

        return $used / $seconds;
    }
}
