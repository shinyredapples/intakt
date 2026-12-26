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
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The Maintainer's way to pick up a head the lane handed over (its CI never started, its review cycles ran out, or its change is past the review size limit): see it, deal with it by hand, and put it back, because the lane no longer looks at a head it handed over. A head the watcher handed back after a failed boot is listed too, with its reason, because it stays parked until someone pushes a fix or asks for another boot (intakt:review:retry).
#[AsCommand(name: 'intakt:lanes:handed-over', description: 'List the heads the review lane handed over because their CI never started, their review cycles ran out or their change is past the review size limit, and the heads handed back after a failed boot, or put the head of one change with review cycles left back in the queue')]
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
        $failedBoots = $this->heads->handedBackAfterFailedBoot();
        if ([] === $handedOver && [] === $failedBoots) {
            $io->success('No head is handed over.');

            return Command::SUCCESS;
        }

        $this->listHandedOver($io, $handedOver);
        $this->listFailedBoots($io, $failedBoots);

        return Command::SUCCESS;
    }

    /**
     * @param list<ReviewLaneHead> $handedOver
     */
    private function listHandedOver(SymfonyStyle $io, array $handedOver): void
    {
        if ([] === $handedOver) {
            return;
        }

        $io->table(['Project', 'Change', 'Head', 'Handed over at'], array_map(
            static fn (ReviewLaneHead $head): array => [$head->project, $head->change, $head->head, $head->handedOverAt?->format(DATE_ATOM)],
            $handedOver,
        ));
    }

    // With the corrective action, because putting such a head back is refused: a push of a fixed head replaces it, and only a retry boots the same commit again. The reason is escaped because it quotes the head's own output, which may hold a tag the console would read as a style.
    /**
     * @param list<ReviewLaneHead> $failedBoots
     */
    private function listFailedBoots(SymfonyStyle $io, array $failedBoots): void
    {
        if ([] === $failedBoots) {
            return;
        }

        $io->text('Handed back after a failed boot (Intakt withdraws any approval of the head and retries until the forge takes it back): push a fix to the change; the new head replaces this one. When the cause was not the change (a refused download, say), `php bin/console intakt:review:retry <change>` boots the same head again.');
        $io->table(['Project', 'Change', 'Head', 'Reason'], array_map(
            static fn (ReviewLaneHead $head): array => [$head->project, $head->change, $head->head, OutputFormatter::escape((string) $head->bootFailure)],
            $failedBoots,
        ));
    }

    // A change out of review cycles is refused, because the lane would hand its head straight back on the next turn: its count stays, and the hand-back that gives a person's head one full review (docs/design/05-architecture/07-reviews.md, Handing an item back) is not built yet. The handed-over state is checked first, so a queued or unknown change is never told it stays handed over.
    private function putBack(SymfonyStyle $io, string $project, string $change): int
    {
        $queued = $this->heads->queued($project, new ChangeId($change));
        if (null !== $queued?->bootFailure && !$queued->handedOverAt instanceof DateTimeImmutable) {
            $io->error(sprintf('The head of change %s of project %s failed to boot, so putting it back would boot it again; push a fix to the change instead, or run `php bin/console intakt:review:retry <change>` when the cause was not the change.', $change, $project));

            return Command::FAILURE;
        }

        if (!$queued?->handedOverAt instanceof DateTimeImmutable) {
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
