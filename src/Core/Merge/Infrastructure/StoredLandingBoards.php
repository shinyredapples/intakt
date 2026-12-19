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

    // In one transaction, so a hand-on that commits between the two reads cannot show one head both landing and waiting.
    public function of(string $project): LandingBoard
    {
        return $this->slots->inOneTransaction(fn (): LandingBoard => new LandingBoard(
            $this->holderOf($project),
            array_map(static fn (ReadyHead $ready): LandingHead => new LandingHead(new ChangeId($ready->change), new CommitId($ready->head), $ready->readyAt), $this->slots->waiting($project)),
        ));
    }

    private function holderOf(string $project): ?LandingHead
    {
        $holder = $this->slots->holderOf($project);
        if (!$holder instanceof LandingSlot || null === $holder->change || null === $holder->head) {
            return null;
        }

        return new LandingHead(
            new ChangeId($holder->change),
            new CommitId($holder->head),
            $this->slots->readyAtOf($project, $holder->change) ?? $holder->takenAt ?? new DateTimeImmutable('@0'),
            $holder->takenAt,
        );
    }
}
