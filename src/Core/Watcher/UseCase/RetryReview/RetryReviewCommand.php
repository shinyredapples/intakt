<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\RetryReview;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:review:retry', description: 'Start a fresh review round on the current head of an open watched pull request that has no published verdict or one with status error, or that is parked for a failed boot and boots now; it approves nothing and skips no check')]
final readonly class RetryReviewCommand
{
    public function __construct(private RetryReview $retry)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The pull request as the forge lists it (its address, or its number on a local forge)')]
        string $change,
        #[Argument(description: 'The full commit hash of the head to retry; refused unless it is the current head')]
        ?string $head = null,
    ): int {
        try {
            $retried = $this->retry->retry($change, $head);
        } catch (ReviewRetryRefused $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        if (null === $retried->fresh) {
            $io->writeln(sprintf('Asked for a fresh round on head %s of %s (project %s); the watcher starts it once the head passes its checks and the review lane admits it.', $retried->head->head->hash, $retried->head->id->value, $retried->project));

            return Command::SUCCESS;
        }

        $io->writeln(sprintf('Started review round %s on head %s of %s (project %s).', $retried->fresh, $retried->head->head->hash, $retried->head->id->value, $retried->project));

        return Command::SUCCESS;
    }
}
