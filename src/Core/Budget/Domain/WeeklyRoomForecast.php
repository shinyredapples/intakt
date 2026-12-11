<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;

// The room is a fraction of the account's whole week, the unit a typical build's share is measured in, so the two divide without conversion.
final readonly class WeeklyRoomForecast
{
    // An hour, because the vendor's reset of one week drifts a little between readings, while a reset further away is another week.
    public const int SAME_RESET_WITHIN_SECONDS = 3600;

    /** @param list<WindowReadingRecord> $readings one account's weekly readings, oldest first */
    public function __construct(
        private array $readings,
    ) {
    }

    // Null is unknown room: a forecast that cannot measure a rate never guesses one.
    public function roomAt(DateTimeImmutable $at): ?float
    {
        $latest = array_last($this->readings);
        if (!$latest instanceof WindowReadingRecord || !$this->isTrustedAt($latest, $at)) {
            return null;
        }

        $baseline = $this->baselineOf($latest);
        if (!$baseline instanceof WindowReadingRecord || $latest->usedPercent < $baseline->usedPercent) {
            return null;
        }

        return max(0.0, 100.0 - $this->projectedPercentAtReset($baseline, $latest)) / 100.0;
    }

    private function isTrustedAt(WindowReadingRecord $latest, DateTimeImmutable $at): bool
    {
        return $latest->resetsAt instanceof DateTimeImmutable
            && $latest->resetsAt > $at
            && $at->getTimestamp() - $latest->takenAt->getTimestamp() <= CeilingStartGuard::TRUSTED_FOR_SECONDS;
    }

    // The week's first reading, as the store keeps it: older, of the same reset within the drift, and not yet reset when the latest was taken.
    private function baselineOf(WindowReadingRecord $latest): ?WindowReadingRecord
    {
        return array_find(
            $this->readings,
            static fn (WindowReadingRecord $reading): bool => $reading->takenAt < $latest->takenAt
                && $reading->resetsAt instanceof DateTimeImmutable
                && $latest->resetsAt instanceof DateTimeImmutable
                && $reading->resetsAt > $latest->takenAt
                && abs($reading->resetsAt->getTimestamp() - $latest->resetsAt->getTimestamp()) <= self::SAME_RESET_WITHIN_SECONDS,
        );
    }

    private function projectedPercentAtReset(WindowReadingRecord $baseline, WindowReadingRecord $latest): float
    {
        $measuredSeconds = $latest->takenAt->getTimestamp() - $baseline->takenAt->getTimestamp();
        $secondsLeft = ($latest->resetsAt?->getTimestamp() ?? $latest->takenAt->getTimestamp()) - $latest->takenAt->getTimestamp();

        // Multiplied before dividing, so a whole-number projection stays exact.
        return $latest->usedPercent + ($latest->usedPercent - $baseline->usedPercent) * $secondsLeft / $measuredSeconds;
    }
}
