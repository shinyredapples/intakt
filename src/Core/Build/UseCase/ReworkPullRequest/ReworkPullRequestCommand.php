<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:build:rework', description: 'Decide whether a pull request Intakt opened may be reworked, count the accepted rework runs per pull request and record the decision; starts no build')]
final readonly class ReworkPullRequestCommand
{
    public function __construct(
        private DecideRework $rework,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The project name')]
        string $project,
        #[Argument('The pull request number')]
        int $number,
    ): int {
        try {
            $decision = $this->rework->decide(new ReworkRequest($project, $number));
        } catch (ForgeReadFailed|ForgeRateLimited|ReworkNotDecided $failure) {
            $io->writeln('rework not decided: '.$failure->getMessage());

            return Command::FAILURE;
        }

        if ($decision->refusal instanceof ReworkRefusal) {
            $io->writeln(sprintf('rework refused (%s): %s', $decision->refusal->value, $decision->refusal->inWords($number, DecideRework::MAX_RUNS)));

            return Command::FAILURE;
        }

        $io->writeln(sprintf('rework accepted: run %d of %d', $decision->run, DecideRework::MAX_RUNS));

        return Command::SUCCESS;
    }
}
