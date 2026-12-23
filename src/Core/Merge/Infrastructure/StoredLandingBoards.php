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
    ) {
    }

    public function of(string $project): LandingBoard
    {
        [$holder, $ready] = $this->slots->boardOf($project);
        if (!$holder instanceof LandingSlot || null === $holder->change || null === $holder->head) {
            return [] === $ready ? LandingBoard::empty() : new LandingBoard(null, array_map($this->waitingHead(...), $ready));
        }

        $own = array_find($ready, static fn (ReadyHead $head): bool => $head->change === $holder->change);
        $merge = $holder->mergeOfThisTurn();

        return new LandingBoard(
            new LandingHead(new ChangeId($holder->change), new CommitId($holder->head), $own->readyAt ?? $holder->takenAt ?? new DateTimeImmutable('@0'), $holder->takenAt, null === $merge ? null : new CommitId($merge)),
            array_map($this->waitingHead(...), array_values(array_filter($ready, static fn (ReadyHead $head): bool => $head->change !== $holder->change))),
        );
    }

    private function waitingHead(ReadyHead $ready): LandingHead
    {
        return new LandingHead(new ChangeId($ready->change), new CommitId($ready->head), $ready->readyAt);
    }
}
