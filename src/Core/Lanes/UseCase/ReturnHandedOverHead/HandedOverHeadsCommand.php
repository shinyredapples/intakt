<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReturnHandedOverHead;

use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

// The Maintainer's way to pick up a head the lane handed over (its CI never started, or its review cycles ran out): see it, deal with it by hand, and put it back, because the lane no longer looks at a head it handed over.
#[AsCommand(name: 'intakt:lanes:handed-over', description: 'List the heads the review lane handed over because their CI never started or their review cycles ran out, or put the head of one change back in the queue')]
final readonly class HandedOverHeadsCommand
{
    public function __construct(
        private ReviewLaneHeads $heads,
        private ClockInterface $clock,
    ) {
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

    private function putBack(SymfonyStyle $io, string $project, string $change): int
    {
        if (!$this->heads->returnHandedOver($project, new ChangeId($change), $this->clock->now())) {
            $io->error(sprintf('No head of change %s of project %s is handed over.', $change, $project));

            return Command::FAILURE;
        }

        $io->success(sprintf('Put the head of change %s of project %s back in the review lane\'s queue; the next look reads its CI again.', $change, $project));

        return Command::SUCCESS;
    }
}
