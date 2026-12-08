<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Domain\BuilderPrompt;
use Intakt\Core\Build\UseCase\BuildTask\BuildStepNotRecorded;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskOutcome;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteRefused;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\HandOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Core\Build\UseCase\HandOverTask\UnfinishedHandOvers;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:build:rework', description: 'Decide whether a pull request Intakt opened may be reworked, count the accepted rework runs per pull request, record the decision, assemble the builder input, then build on the pull request\'s branch and push the new head signed to the same pull request, recording each step in the ledger, and hand the task over at the run limit, first finishing a hand-over of the pull request that stopped half-way')]
final readonly class ReworkPullRequestCommand
{
    public function __construct(
        private ReworkRun $run,
        private BuilderPrompt $prompt,
        private HandOverTask $handOver,
        private UnfinishedHandOvers $unfinished,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] ReworkPullRequestInput $input): int
    {
        $completed = $this->completedUnfinishedHandOvers($io, $input);

        if (null === $completed) {
            return Command::FAILURE;
        }

        $refusal = $this->refusalOf($input);

        if (null !== $refusal) {
            $io->writeln($refusal);

            return Command::FAILURE;
        }

        $end = $this->ranRework($io, $input);

        if (!$end instanceof ReworkRunEnd) {
            return Command::FAILURE;
        }

        // Not reported twice, because this request already completed and reported this task's hand-over first, and a task has one hand-over until its next build step.
        if ($end->handOver instanceof HandedOverTask && !in_array($end->handOver->task, $completed, true)) {
            $this->reportedHandOver($io, $end->handOver);
        }

        return $this->ended($io, $end, $input->number);
    }

    // Before any check of the request, because a hand-over that stopped halfway must be finished even when the pull request is no longer open or has nothing left to rework (#4503, D1). The issues whose hand-overs it completed, or null when one stopped again, so the request ends there and the next one tries again first.
    /**
     * @return ?list<int>
     */
    private function completedUnfinishedHandOvers(SymfonyStyle $io, ReworkPullRequestInput $input): ?array
    {
        $completed = [];

        foreach ($this->unfinished->ofPullRequest($input->project, $input->number) as $task) {
            if (!$this->reportedHandOver($io, $task)) {
                return null;
            }

            $completed[] = $task->task;
        }

        return $completed;
    }

    private function refusalOf(ReworkPullRequestInput $input): ?string
    {
        foreach (['remote' => $input->remote, 'directory' => $input->directory, 'image' => $input->image] as $name => $value) {
            if (null === $value || '' === $value) {
                return sprintf('The --%s option is required.', $name);
            }
        }

        $remote = $this->run->refusalOfRemote($input->project, (string) $input->remote);

        // Escaped, because the refusal quotes the remote the operator typed, which can hold "<".
        return null === $remote ? null : OutputFormatter::escape($remote);
    }

    private function ranRework(SymfonyStyle $io, ReworkPullRequestInput $input): ?ReworkRunEnd
    {
        try {
            return $this->run->run(
                new ReworkBuildRequest(new ReworkRequest($input->project, $input->number), (string) $input->remote, (string) $input->directory, (string) $input->image),
                $io->writeln(...),
                fn (ReworkInput $assembled) => $this->preview($io, $assembled),
            );
        } catch (BuildStepNotRecorded|PushRemoteRefused $failure) {
            $io->writeln('rework not built: '.$failure->getMessage());

            return null;
        }
    }

    private function reportedHandOver(SymfonyStyle $io, HandedOverTask $task): bool
    {
        try {
            $this->handOver->handOver($task);
        } catch (TaskNotHandedOver $failure) {
            $io->writeln('not handed over: '.$failure->getMessage());

            return false;
        }

        $io->writeln(sprintf('handed over: issue %d is labelled %s and waits for you', $task->task, HandOverTask::LABEL));

        return true;
    }

    private function ended(SymfonyStyle $io, ReworkRunEnd $end, int $number): int
    {
        if (!$end->outcome instanceof BuildTaskOutcome || !$end->request instanceof BuildTaskRequest) {
            return $end->failed() ? Command::FAILURE : Command::SUCCESS;
        }

        // Escaped, because git accepts "<" and ">" in a branch name, which the formatter would read as a tag.
        return $this->reported($io, $end->outcome, sprintf('rework pushed: the new head is on %s, the branch of pull request %d', OutputFormatter::escape($end->request->branch), $number));
    }

    private function preview(SymfonyStyle $io, ReworkInput $assembled): void
    {
        if ($io->isVerbose()) {
            $io->writeln($this->terminalSafe($this->prompt->textFor($assembled->brief())), OutputInterface::OUTPUT_RAW);
        }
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

    // Fixed words for a question, never the question, because the builder wrote it.
    private function reported(SymfonyStyle $io, BuildTaskOutcome $outcome, string $pushed): int
    {
        foreach ($outcome->passedSteps() as $step) {
            $io->writeln($step->value.' passed');
        }

        $io->writeln(match (true) {
            // Escaped, because a failure can quote a git or forge message that holds "<", which the formatter would read as a tag.
            $outcome->failed() => sprintf('%s failed: %s', $outcome->last->value, OutputFormatter::escape((string) $outcome->failure)),
            $outcome->parked() => sprintf('%s asked: the task is parked until its question is answered', $outcome->last->value),
            default => $pushed,
        });

        return $outcome->failed() ? Command::FAILURE : Command::SUCCESS;
    }
}
