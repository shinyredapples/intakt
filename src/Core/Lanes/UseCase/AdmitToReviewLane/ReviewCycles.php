<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\AdmitToReviewLane;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeRequests;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// A round runs at most the configured review cycles, then its head goes to the Maintainer: see docs/plan.md, T57. The count is the change's, over every head it pushed, so a new head of a change that ran out runs out too.
final readonly class ReviewCycles
{
    private ReviewCycleLimit $limit;

    public function __construct(
        private ChangeRequests $requests,
        private ReviewLaneHeads $heads,
        private Ledger $ledger,
        private LoggerInterface $logger,
        #[Autowire(param: LanesServices::REVIEW_CYCLE_LIMIT)]
        int $limit,
    ) {
        $this->limit = new ReviewCycleLimit($limit);
    }

    // A head out of cycles is left out of the choice even when its hand-over did not happen, because no turn may start a cycle past the limit; a hand-over the guard refused belongs to a replaced or changed head, and one the ledger refused is tried again on the next turn.
    public function withCyclesLeft(ReviewLaneChoice $choice, DateTimeImmutable $at): ReviewLaneChoice
    {
        $outOfCycles = $this->outOfCycles([...$choice->chosen, ...$choice->backups]);
        foreach ($outOfCycles as [$looked, $cycles]) {
            $this->handOver($looked, $cycles, $at);
        }

        return $choice->without(array_column($outOfCycles, 0));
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

    // The hand-over and its record commit together, so a head never leaves the queue without the cause a reader looks for.
    private function handOver(LookedHead $looked, int $cycles, DateTimeImmutable $at): void
    {
        $this->heads->atomically(fn (): bool => $this->heads->handOverInsteadOfChoosing($looked, $at) && $this->recorded($looked, $cycles));
    }

    private function recorded(LookedHead $looked, int $cycles): bool
    {
        $head = $looked->head;
        $payload = json_encode(['project' => $head->project, 'change' => $head->change, 'head' => $head->head, 'cause' => OutcomeCause::ReviewCycles->value, 'cycles' => $cycles], JSON_THROW_ON_ERROR);
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewCyclesHandedOver, $payload, $head->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The hand-over of a head whose review cycles ran out was not recorded, so the head stays queued and the next turn hands it over again.', ['project' => $head->project, 'change' => $head->change, 'head' => $head->head, 'reason' => $recorded->failure]);
        }

        return $recorded->succeeded();
    }
}
