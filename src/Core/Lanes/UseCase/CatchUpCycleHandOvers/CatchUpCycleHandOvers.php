<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\CatchUpCycleHandOvers;

use Intakt\Core\Lanes\Contract\CycleHandOverCatchUp;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use JsonException;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

// Queues the publication of every head still handed over at the review cycle limit whose ledger shows no published hand-over, through the same command a new hand-over sends, so the forge's checks of the head, the change and what it already shows decide what is written. The numbers are the limit in force at the hand-over, never the one configured now.
final readonly class CatchUpCycleHandOvers implements CycleHandOverCatchUp
{
    public function __construct(
        private ReviewLaneHeads $heads,
        private Ledger $ledger,
        private MessageBusInterface $commands,
        private LoggerInterface $logger,
        // From the operator, because a row written before a hand-over recorded its limit cannot tell which limit was in force; 0 when nobody confirmed one.
        #[Autowire(param: LanesServices::UNRECORDED_REVIEW_CYCLE_LIMIT)]
        private int $unrecordedLimit,
    ) {
    }

    #[Override]
    public function catchUpIn(string $project): void
    {
        $handedOver = array_filter($this->heads->handedOver(), static fn (ReviewLaneHead $head): bool => $project === $head->project);
        if ([] === $handedOver) {
            return;
        }

        $rows = $this->rowsOf($project);
        foreach ($handedOver as $head) {
            $this->catchUp($head, $rows);
        }
    }

    // In append order, so the newest hand-over of a head decides its cause and a publication counts only after it.
    /**
     * @return list<array{LedgerEventKind, array<mixed>}>
     */
    private function rowsOf(string $project): array
    {
        $rows = [];
        foreach ($this->ledger->readOfKinds(LedgerEventKind::CiStartHandedOver, LedgerEventKind::ReviewCyclesHandedOver, LedgerEventKind::ReviewCyclesHandOverPublished) as $recorded) {
            $payload = $this->payloadOf($recorded);
            if ($project === ($payload['project'] ?? null)) {
                $rows[] = [$recorded->event->kind, $payload];
            }
        }

        return $rows;
    }

    /**
     * @return array<mixed>
     */
    private function payloadOf(RecordedEvent $recorded): array
    {
        try {
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($payload) ? $payload : [];
    }

    /**
     * @param list<array{LedgerEventKind, array<mixed>}> $rows
     */
    private function catchUp(ReviewLaneHead $head, array $rows): void
    {
        $handOver = $this->unpublishedCycleHandOver($head, $rows);
        if (null === $handOver) {
            return;
        }

        $limit = $this->limitOf($handOver, $head);
        if (null !== $limit) {
            $this->commands->dispatch(new PublishReviewCyclesHandOver($head->project, $head->change, $head->head, $limit));
        }
    }

    // A head whose newest hand-over is a missed CI start keeps that path, which publishes nothing.
    /**
     * @param list<array{LedgerEventKind, array<mixed>}> $rows
     *
     * @return ?array<mixed>
     */
    private function unpublishedCycleHandOver(ReviewLaneHead $head, array $rows): ?array
    {
        $handOver = null;
        foreach ($rows as [$kind, $payload]) {
            if ($head->change !== ($payload['change'] ?? null) || $head->head !== ($payload['head'] ?? null)) {
                continue;
            }

            $handOver = match ($kind) {
                LedgerEventKind::ReviewCyclesHandedOver => $payload,
                LedgerEventKind::CiStartHandedOver, LedgerEventKind::ReviewCyclesHandOverPublished => null,
                default => $handOver,
            };
        }

        return $handOver;
    }

    // Never today's setting, because the caller must read the limit the head was handed over under; a limit below 1 is no proof of any, so nothing is published for it.
    /**
     * @param array<mixed> $handOver
     */
    private function limitOf(array $handOver, ReviewLaneHead $head): ?int
    {
        $limit = array_key_exists('limit', $handOver) ? $handOver['limit'] : $this->unrecordedLimit;
        if (is_int($limit) && $limit >= 1) {
            return $limit;
        }

        $this->logger->warning('The hand-over of {head} of {project} at the review cycle limit records no limit, so it is not published until the operator confirms the limit in force when it was handed over (INTAKT_UNRECORDED_REVIEW_CYCLE_LIMIT).', ['project' => $head->project, 'change' => $head->change, 'head' => $head->head, 'recorded' => $handOver['limit'] ?? null]);

        return null;
    }
}
