<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReturnHandedOverHead;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The Maintainer's way to pick up a head the lane handed over (its CI never started, or its review cycles ran out): see it, deal with it by hand, and put it back, because the lane no longer looks at a head it handed over.
#[AsCommand(name: 'intakt:lanes:handed-over', description: 'List the heads the review lane handed over because their CI never started or their review cycles ran out, or put the head of one change with review cycles left back in the queue')]
final readonly class HandedOverHeadsCommand
{
    private ReviewCycleLimit $limit;

    public function __construct(
        private ReviewLaneHeads $heads,
        private ChangeRequests $requests,
        private ClockInterface $clock,
        #[Autowire(param: LanesServices::REVIEW_CYCLE_LIMIT)]
        int $limit,
    ) {
        $this->limit = new ReviewCycleLimit($limit);
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The project of the head to put back, as named in the configuration')]
        ?string $project = null,
        #[Argument('The change (pull request address) of the head to put back')]
        ?string $change = null,
    ): int {
        if (null === $project && null === $change) {
            return $this->list($io);
        }

        if (null === $project || null === $change || '' === trim($change)) {
            $io->error('Name both the project and the change of the head to put back.');

            return Command::FAILURE;
        }

        return $this->putBack($io, $project, trim($change));
    }

    private function list(SymfonyStyle $io): int
    {
        $handedOver = $this->heads->handedOver();
        if ([] === $handedOver) {
            $io->success('No head is handed over.');

            return Command::SUCCESS;
        }

        $io->table(['Project', 'Change', 'Head', 'Handed over at'], array_map(
            static fn (ReviewLaneHead $head): array => [$head->project, $head->change, $head->head, $head->handedOverAt?->format(DATE_ATOM)],
            $handedOver,
        ));

        return Command::SUCCESS;
    }

    // A change out of review cycles is refused, because the lane would hand its head straight back on the next turn: its count stays, and the hand-back that gives a person's head one full review (docs/design/05-architecture/07-reviews.md, Handing an item back) is not built yet. The handed-over state is checked first, so a queued or unknown change is never told it stays handed over.
    private function putBack(SymfonyStyle $io, string $project, string $change): int
    {
        if (!$this->heads->queued($project, new ChangeId($change))?->handedOverAt instanceof DateTimeImmutable) {
            return $this->notHandedOver($io, $project, $change);
        }

        $cycles = $this->requests->completedCycles($project, $change);
        if ($this->limit->hasRunOutAfter($cycles)) {
            $io->error(sprintf('Change %s of project %s has completed %d review cycles (limit %d), so the review lane would hand its head over again; it stays handed over.', $change, $project, $cycles, $this->limit->cycles));

            return Command::FAILURE;
        }

        if (!$this->heads->returnHandedOver($project, new ChangeId($change), $this->clock->now())) {
            return $this->notHandedOver($io, $project, $change);
        }

        $io->success(sprintf('Put the head of change %s of project %s back in the review lane\'s queue; the next look reads its CI again.', $change, $project));

        return Command::SUCCESS;
    }

    private function notHandedOver(SymfonyStyle $io, string $project, string $change): int
    {
        $io->error(sprintf('No head of change %s of project %s is handed over.', $change, $project));

        return Command::FAILURE;
    }
}
