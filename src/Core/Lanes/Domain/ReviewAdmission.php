<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;
use NoDiscard;

// Only chooses and writes nothing, because a pending head holds no review slot and no lane lock, so taking them stays with the caller: see docs/design/05-architecture/08-merge.md.
final readonly class ReviewAdmission
{
    // 30 minutes because it is the design's time after which a slow pipeline is admitted by age, so fast ones do not starve it: see docs/design/05-architecture/08-merge.md.
    private const int ADMIT_PENDING_AFTER_SECONDS = 30 * 60;

    /**
     * @param list<LookedHead> $heads
     *
     * @return list<ReviewLaneHead>
     */
    #[NoDiscard]
    public function take(array $heads, DateTimeImmutable $now, int $freeSlots): array
    {
        if ($freeSlots <= 0) {
            return [];
        }

        $taken = [...$this->finished($heads, $now), ...$this->agedPending($heads, $now)];

        return array_slice($taken, 0, $freeSlots);
    }

    /**
     * @param list<LookedHead> $heads
     *
     * @return list<ReviewLaneHead>
     */
    private function finished(array $heads, DateTimeImmutable $now): array
    {
        $finished = array_values(array_filter($heads, static fn (LookedHead $looked): bool => HeadLook::Finished === $looked->look));

        // A look that found CI finished but got no number wrote no mark, so its head finished now, after every marked one.
        $marked = static fn (LookedHead $looked): int => $looked->head->ciFinishedAt instanceof DateTimeImmutable ? 0 : 1;
        // At the same instant the marked head still goes first, because its mark is the recorded fact.
        usort($finished, static fn (LookedHead $one, LookedHead $other): int => [$one->head->ciFinishedAt ?? $now, $marked($one)] <=> [$other->head->ciFinishedAt ?? $now, $marked($other)]);

        return array_map(static fn (LookedHead $looked): ReviewLaneHead => $looked->head, $finished);
    }

    /**
     * @param list<LookedHead> $heads
     *
     * @return list<ReviewLaneHead>
     */
    private function agedPending(array $heads, DateTimeImmutable $now): array
    {
        $since = $now->modify(sprintf('-%d seconds', self::ADMIT_PENDING_AFTER_SECONDS));
        $aged = array_values(array_filter($heads, static fn (LookedHead $looked): bool => HeadLook::Pending === $looked->look && $looked->head->pendingSince instanceof DateTimeImmutable && $looked->head->pendingSince <= $since));

        return $this->oldestFirst($aged, static fn (LookedHead $looked): DateTimeImmutable => $looked->head->pendingSince ?? $now);
    }

    /**
     * @param list<LookedHead>                        $heads
     * @param callable(LookedHead): DateTimeImmutable $moment
     *
     * @return list<ReviewLaneHead>
     */
    private function oldestFirst(array $heads, callable $moment): array
    {
        usort($heads, static fn (LookedHead $one, LookedHead $other): int => $moment($one) <=> $moment($other));

        return array_map(static fn (LookedHead $looked): ReviewLaneHead => $looked->head, $heads);
    }
}
