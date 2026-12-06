<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;

// Finished CI first, then heads pending long enough, oldest pending first, so a slow pipeline is not starved by fast ones: see docs/design/05-architecture/08-merge.md (Waiting for CI).
final readonly class ReviewAdmission
{
    // 30 minutes because it is the set time the design names for admission by age.
    private const int ADMITTED_BY_AGE_AFTER_SECONDS = 30 * 60;

    // The looked-at heads come in the queue's order, so finished heads keep it.
    /**
     * @param list<LookedAtHead> $looked
     */
    public function __construct(
        private array $looked,
        private DateTimeImmutable $now,
    ) {
    }

    /**
     * @return list<ReviewLaneHead>
     */
    public function inTakingOrder(): array
    {
        return [...$this->finished(), ...$this->pendingLongEnough()];
    }

    /**
     * @return list<ReviewLaneHead>
     */
    public function chosenFor(int $freeSlots): array
    {
        return array_slice($this->inTakingOrder(), 0, max(0, $freeSlots));
    }

    // A finished head is never postponed, because the next turn takes it at once when this one had no slot for it.
    /**
     * @param list<ReviewLaneHead> $kept
     *
     * @return list<ReviewLaneHead>
     */
    public function waitingApartFrom(array $kept): array
    {
        return $this->headsOf(array_filter(
            $this->looked,
            static fn (LookedAtHead $looked): bool => $looked->look->looksAgain() && !$looked->isAmong($kept),
        ));
    }

    /**
     * @return list<ReviewLaneHead>
     */
    private function finished(): array
    {
        return $this->headsOf(array_filter($this->looked, static fn (LookedAtHead $looked): bool => HeadLook::Finished === $looked->look));
    }

    /**
     * @param array<LookedAtHead> $looked
     *
     * @return list<ReviewLaneHead>
     */
    private function headsOf(array $looked): array
    {
        return array_values(array_map(static fn (LookedAtHead $one): ReviewLaneHead => $one->head, $looked));
    }

    // A head without runs never has a pending_since, so it never ages in: the missed CI start is its own path.
    /**
     * @return list<ReviewLaneHead>
     */
    private function pendingLongEnough(): array
    {
        $pendingBefore = $this->now->modify(sprintf('-%d seconds', self::ADMITTED_BY_AGE_AFTER_SECONDS));
        $aged = $this->headsOf(array_filter($this->looked, static fn (LookedAtHead $looked): bool => $looked->isPendingSince($pendingBefore)));
        usort($aged, static fn (ReviewLaneHead $one, ReviewLaneHead $other): int => $one->pendingSince <=> $other->pendingSince);

        return $aged;
    }
}
