<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\AdmitToReviewLane;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\UsedReviewCycles;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\PublicationHolds;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockInterface;

// A round runs at most the configured review cycles, then its head goes to the Maintainer: see docs/plan.md, T57. The count is the change's, over every head it pushed, so a new head of a change that ran out runs out too; a red-CI send-back past the two free ones in a row counts as a cycle (RedCiSendBack).
final readonly class ReviewCycles
{
    private ReviewCycleLimit $limit;

    public function __construct(
        private UsedReviewCycles $used,
        private PublicationHolds $publications,
        private ReviewLaneHeads $heads,
        private Ledger $ledger,
        private LoggerInterface $logger,
        #[Autowire(param: LanesServices::REVIEW_CYCLE_LIMIT)]
        int $limit,
    ) {
        $this->limit = new ReviewCycleLimit($limit);
    }

    // Every candidate's verdict publications are held from the count until the choice commits, because a verdict published in between could bring the change to its limit after the count let it in. A candidate whose publication is on the way is left out and stays due for the next turn, which counts that verdict. A head out of cycles is left out even when its hand-over did not happen, because no turn may start a cycle past the limit; a hand-over the guard refused belongs to a replaced or changed head, and one the ledger refused is tried again on the next turn.
    /**
     * @return list<AdmittedHead>
     */
    public function chooseWithCyclesLeft(ReviewLaneChoice $choice, DateTimeImmutable $at, DateTimeImmutable $lookAgainAt): array
    {
        $held = $this->held([...$choice->chosen, ...$choice->backups]);

        try {
            $counted = $choice->without($this->busy($held));
            $outOfCycles = $this->outOfCycles([...$counted->chosen, ...$counted->backups]);
            foreach ($outOfCycles as [$looked, $cycles]) {
                $this->handOver($looked, $cycles, $at);
            }

            return $this->heads->chooseAllForReview($counted->without(array_column($outOfCycles, 0)), $lookAgainAt);
        } finally {
            foreach ($held as [, $lock]) {
                $lock?->release();
            }
        }
    }

    public function haveRunOutAfter(int $cycles): bool
    {
        return $this->limit->hasRunOutAfter($cycles);
    }

    // For a red head, which is never a candidate, so a change whose last cycle a red-CI send-back used goes to the Maintainer with the same cause and record instead of being sent back again.
    public function handOverRed(ReviewLaneHead $red, int $cycles, DateTimeImmutable $at): void
    {
        $this->heads->atomically(fn (): bool => $this->heads->handOverWhileRed($red, $at) && $this->recorded($red, $cycles));
    }

    /**
     * @param list<LookedHead> $candidates
     *
     * @return list<array{LookedHead, ?LockInterface}>
     */
    private function held(array $candidates): array
    {
        return array_map(
            fn (LookedHead $looked): array => [$looked, $this->publications->tryToHold($looked->head->project, $looked->head->change)],
            $candidates,
        );
    }

    /**
     * @param list<array{LookedHead, ?LockInterface}> $held
     *
     * @return list<LookedHead>
     */
    private function busy(array $held): array
    {
        return array_column(array_values(array_filter($held, static fn (array $hold): bool => !$hold[1] instanceof LockInterface)), 0);
    }

    /**
     * @param list<LookedHead> $candidates
     *
     * @return list<array{LookedHead, int}>
     */
    private function outOfCycles(array $candidates): array
    {
        $outOfCycles = [];
        foreach ($candidates as $looked) {
            $cycles = $this->used->of($looked->head->project, $looked->head->change);
            if ($this->limit->hasRunOutAfter($cycles)) {
                $outOfCycles[] = [$looked, $cycles];
            }
        }

        return $outOfCycles;
    }

    // The hand-over and its record commit together, so a head never leaves the queue without the cause a reader looks for.
    private function handOver(LookedHead $looked, int $cycles, DateTimeImmutable $at): void
    {
        $this->heads->atomically(fn (): bool => $this->heads->handOverInsteadOfChoosing($looked, $at) && $this->recorded($looked->head, $cycles));
    }

    private function recorded(ReviewLaneHead $head, int $cycles): bool
    {
        $payload = json_encode(['project' => $head->project, 'change' => $head->change, 'head' => $head->head, 'cause' => OutcomeCause::ReviewCycles->value, 'cycles' => $cycles], JSON_THROW_ON_ERROR);
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewCyclesHandedOver, $payload, $head->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The hand-over of a head whose review cycles ran out was not recorded, so the head stays queued and the next turn hands it over again.', ['project' => $head->project, 'change' => $head->change, 'head' => $head->head, 'reason' => $recorded->failure]);
        }

        return $recorded->succeeded();
    }
}
