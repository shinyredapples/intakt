<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\AdmitToReviewLane;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

// A round runs at most the configured review cycles, then its head goes to the Maintainer: see docs/plan.md, T57. The count is the change's, over every head it pushed, so a new head of a change that ran out runs out too.
final readonly class ReviewCycles
{
    private ReviewCycleLimit $limit;

    public function __construct(
        private ChangeRequests $requests,
        private PublicationHolds $publications,
        private ReviewLaneHeads $heads,
        private Ledger $ledger,
        private MessageBusInterface $commands,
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

    // Counted again when the round starts, because a verdict published after the choice committed and before the start could have used the last cycle. Held through the start's commit, so no verdict lands between this count and the round; not waited for, so an admitted head whose publication is on the way stays queued and a later tick admits and counts it again. A hand-over the guard refused belongs to a replaced, changed or rechosen head, and one the ledger refused leaves the head queued for the next tick.
    /**
     * @param Closure(): void $start
     */
    public function startWithCyclesLeft(AdmittedHead $admitted, Closure $start, DateTimeImmutable $at): void
    {
        $head = $admitted->head;
        $lock = $this->publications->tryToHold($head->project, $head->change);
        if (!$lock instanceof LockInterface) {
            $this->logger->info('A verdict of the change is being published, so its admitted head stays queued and a later tick counts its review cycles again.', ['project' => $head->project, 'change' => $head->change, 'head' => $head->head]);

            return;
        }

        try {
            $this->startOrHandOver($admitted, $start, $at);
        } finally {
            $lock->release();
        }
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
            $cycles = $this->requests->completedCycles($looked->head->project, $looked->head->change);
            if ($this->limit->hasRunOutAfter($cycles)) {
                $outOfCycles[] = [$looked, $cycles];
            }
        }

        return $outOfCycles;
    }

    // The hand-over, its record and the publication of the hand-over commit together, so a head never leaves the queue without the cause a reader looks for, and a caller waiting on the head gets its answer once the hand-over stands.
    private function handOver(LookedHead $looked, int $cycles, DateTimeImmutable $at): void
    {
        $this->heads->atomically(fn (): bool => $this->heads->handOverInsteadOfChoosing($looked, $at) && $this->recorded($looked->head, $cycles));
    }

    private function recorded(ReviewLaneHead $head, int $cycles): bool
    {
        $payload = json_encode(['project' => $head->project, 'change' => $head->change, 'head' => $head->head, 'cause' => OutcomeCause::ReviewCycles->value, 'cycles' => $cycles, 'limit' => $this->limit->cycles], JSON_THROW_ON_ERROR);
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewCyclesHandedOver, $payload, $head->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The hand-over of a head whose review cycles ran out was not recorded, so the head stays queued and the next turn hands it over again.', ['project' => $head->project, 'change' => $head->change, 'head' => $head->head, 'reason' => $recorded->failure]);

            return false;
        }

        $this->commands->dispatch(new PublishReviewCyclesHandOver($head->project, $head->change, $head->head, $this->limit->cycles));

        return true;
    }

    /**
     * @param Closure(): void $start
     */
    private function startOrHandOver(AdmittedHead $admitted, Closure $start, DateTimeImmutable $at): void
    {
        $head = $admitted->head;
        $cycles = $this->requests->completedCycles($head->project, $head->change);
        if (!$this->limit->hasRunOutAfter($cycles)) {
            $start();

            return;
        }

        $this->heads->atomically(fn (): bool => $this->heads->handOverInsteadOfTaking($admitted, $at) && $this->recorded($head, $cycles));
    }
}
