<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\BuilderPrompt;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:build:rework', description: 'Decide whether a pull request Intakt opened may be reworked, count the accepted rework runs per pull request, record the decision and assemble the builder input; starts no build')]
final readonly class ReworkPullRequestCommand
{
    public function __construct(
        private DecideRework $rework,
        private AssembleReworkInput $input,
        private BuilderPrompt $prompt,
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
            $request = new ReworkRequest($project, $number);
            $decision = $this->rework->decide($request);
        } catch (ForgeReadFailed|ForgeRateLimited|ReworkNotDecided $failure) {
            $io->writeln('rework not decided: '.$failure->getMessage());

            return Command::FAILURE;
        }

        if ($decision->refusal instanceof ReworkRefusal) {
            $io->writeln(sprintf('rework refused (%s): %s', $decision->refusal->value, $decision->refusal->inWords($number, DecideRework::MAX_RUNS)));

            return Command::FAILURE;
        }

        $io->writeln(sprintf('rework accepted: run %d of %d', $decision->run, DecideRework::MAX_RUNS));

        return $this->assembled($io, $request, $decision);
    }

    // After the accepted line, which keeps its text, so a failure here leaves the decision recorded and says only that no input exists.
    private function assembled(SymfonyStyle $io, ReworkRequest $request, ReworkDecision $decision): int
    {
        // Because an accepted decision always names its pull request, and one without it has nothing to assemble.
        if (!$decision->change instanceof OpenChange) {
            return Command::SUCCESS;
        }

        try {
            $brief = $this->input->assemble($request, $decision->change);
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ReworkInputNotAssembled $failure) {
            $io->writeln('rework input not assembled: '.$failure->getMessage());

            return Command::FAILURE;
        }

        $io->writeln($this->summaryOf($brief->rework));

        if ($io->isVerbose()) {
            $io->writeln($this->prompt->textFor($brief));
        }

        return Command::SUCCESS;
    }

    private function summaryOf(?Rework $rework): string
    {
        if (!$rework instanceof Rework) {
            return 'rework input assembled: nothing to rework';
        }

        return sprintf('rework input assembled: %d findings in the act list, %d other reviews, %d failed checks', count($rework->actList), count($rework->otherReviews), count($rework->failedChecks));
    }
}
