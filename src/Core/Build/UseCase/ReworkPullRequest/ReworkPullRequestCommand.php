<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\BuilderPrompt;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\HandOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:build:rework', description: 'Decide whether a pull request Intakt opened may be reworked, count the accepted rework runs per pull request, record the decision, hand the task over at the run limit and assemble the builder input; starts no build')]
final readonly class ReworkPullRequestCommand
{
    public function __construct(
        private DecideRework $rework,
        private AssembleReworkInput $input,
        private BuilderPrompt $prompt,
        private TaskOfChange $tasks,
        private HandOverTask $handOver,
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
            $this->handedOver($io, $request, $decision);

            return Command::FAILURE;
        }

        $io->writeln(sprintf('rework accepted: run %d of %d', $decision->run, DecideRework::MAX_RUNS));

        return $this->assembled($io, $request, $decision);
    }

    // On every refusal at the limit, not only the first, because a stop between the limit's notice and the hand-over leaves it to the next request, which only completes it.
    private function handedOver(SymfonyStyle $io, ReworkRequest $request, ReworkDecision $decision): void
    {
        if (ReworkRefusal::RunLimitReached !== $decision->refusal || !$decision->change instanceof OpenChange) {
            return;
        }

        $task = $this->tasks->numberOf($request->project, $decision->change);

        if (null === $task) {
            $io->writeln(sprintf('not handed over: no build of this install names the task of pull request %d', $request->number));

            return;
        }

        try {
            $this->handOver->handOver(new HandedOverTask($request->project, $task, OutcomeCause::ReviewCycles, $decision->change->id->value, $decision->change->head->hash));
        } catch (TaskNotHandedOver $failure) {
            $io->writeln('not handed over: '.$failure->getMessage());

            return;
        }

        $io->writeln(sprintf('handed over: issue %d is labelled %s and waits for you', $task, HandOverTask::LABEL));
    }

    // After the accepted line, which keeps its text, so a failure here leaves the decision recorded and says only that no input exists.
    private function assembled(SymfonyStyle $io, ReworkRequest $request, ReworkDecision $decision): int
    {
        // Because an accepted decision always names its pull request, and one without it has nothing to assemble.
        if (!$decision->change instanceof OpenChange) {
            return Command::SUCCESS;
        }

        try {
            $brief = $this->input->assemble($request, $decision->change, $decision->failedChecks);
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ReworkInputNotAssembled $failure) {
            $io->writeln('rework input not assembled: '.$failure->getMessage());

            return Command::FAILURE;
        }

        $io->writeln($this->summaryOf($brief->rework));

        if ($io->isVerbose()) {
            $io->writeln($this->terminalSafe($this->prompt->textFor($brief)), OutputInterface::OUTPUT_RAW);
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

    // Raw, so a reviewer's `<info>` stays the text it is, and each control byte other than a line break or tab shown as `\xNN` (a C1 control as `\u{NN}`), because the prompt carries forge text that could otherwise move the cursor or rewrite the terminal.
    private function terminalSafe(string $prompt): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/',
            static fn (array $control): string => 1 === strlen($control[0]) ? sprintf('\x%02X', ord($control[0])) : sprintf('\u{%02X}', ord($control[0][1])),
            $prompt,
        );
    }
}
