<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Merge\Contract\LandingBoard;
use Intakt\Core\Merge\Contract\LandingBoards;
use Intakt\Core\Merge\Contract\LandingHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(LandingBoards::class)]
final readonly class StoredLandingBoards implements LandingBoards
{
    public function __construct(
        private LandingSlots $slots,
        private LandingOrder $order,
    ) {
    }

    public function of(string $project): LandingBoard
    {
        [$holder, $ready] = $this->slots->boardOf($project);
        if (!$holder instanceof LandingSlot || null === $holder->change || null === $holder->head) {
            return [] === $ready ? LandingBoard::empty() : new LandingBoard(null, $this->waitingHeads($ready));
        }

        $own = array_find($ready, static fn (ReadyHead $head): bool => $head->change === $holder->change);
        $merge = $holder->mergeOfThisTurn();

        return new LandingBoard(
            new LandingHead(new ChangeId($holder->change), new CommitId($holder->head), $own->readyAt ?? $holder->takenAt ?? new DateTimeImmutable('@0'), $holder->takenAt, null === $merge ? null : new CommitId($merge)),
            $this->waitingHeads(array_values(array_filter($ready, static fn (ReadyHead $head): bool => $head->change !== $holder->change))),
        );
    }

    /**
     * @param list<ReadyHead> $oldestFirst
     *
     * @return list<LandingHead>
     */
    private function waitingHeads(array $oldestFirst): array
    {
        return array_map(static fn (ReadyHead $ready): LandingHead => new LandingHead(new ChangeId($ready->change), new CommitId($ready->head), $ready->readyAt), $this->order->blockersFirst($oldestFirst));
    }
}
