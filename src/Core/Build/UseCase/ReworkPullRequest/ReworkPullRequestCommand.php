<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\MergeMainCause;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Core\Build\UseCase\BuildTask\BuildStepNotRecorded;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskOutcome;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteCheck;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteRefused;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\HandOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Core\Build\UseCase\HandOverTask\UnfinishedHandOvers;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:build:rework', description: 'Decide whether a pull request Intakt opened may be reworked, count the accepted rework runs per pull request, record the decision, assemble the Developer\'s input, then build on the pull request\'s branch and push the new head signed to the same pull request, recording each step in the ledger, hold a head the build left unchanged for a change outside it until main moves, and hand the task over at the run limit, first finishing a hand-over of the pull request that stopped half-way')]
final readonly class ReworkPullRequestCommand
{
    public function __construct(
        private DecideRework $rework,
        private AssembleReworkInput $input,
        private DeveloperPrompt $prompt,
        private BuildTask $builds,
        private PushRemoteCheck $remotes,
        private TaskOfChange $tasks,
        private HandOverTask $handOver,
        private UnfinishedHandOvers $unfinished,
        private NewestBuildStep $buildSteps,
        private HeldHeads $holds,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] ReworkPullRequestInput $input): int
    {
        $completed = $this->completedUnfinishedHandOvers($io, $input);

        if (null === $completed) {
            return Command::FAILURE;
        }

        // Before the decision, because an accepted decision counts a run, and a run that cannot start must not use one up.
        $refusal = $this->refusalOf($input);

        if (null !== $refusal) {
            $io->writeln($refusal);

            return Command::FAILURE;
        }

        try {
            $request = new ReworkRequest($input->project, $input->number);
            $decision = $this->rework->decide($request);
        } catch (ForgeReadFailed|ForgeRateLimited|ReworkNotDecided $failure) {
            $io->writeln('rework not decided: '.$failure->getMessage());

            return Command::FAILURE;
        }

        if ($decision->refusal instanceof ReworkRefusal) {
            $io->writeln(sprintf('rework refused (%s): %s', $decision->refusal->value, $decision->refusal->inWords($input->number, DecideRework::MAX_RUNS)));
            $handOver = $this->handOverAtTheLimit($io, $request, $decision);

            // Not reported twice, because this request already completed and reported this task's hand-over first, and a task has one hand-over until its next build step.
            if ($handOver instanceof HandedOverTask && !in_array($handOver->task, $completed, true)) {
                $this->reportedHandOver($io, $handOver);
            }

            return Command::FAILURE;
        }

        $io->writeln($decision->blockerMerge instanceof CommitId
            ? sprintf('rework accepted: a merge of main that must bring in the blocker\'s merge commit %s, counted as no run', $decision->blockerMerge->hash)
            : sprintf('rework accepted: run %d of %d', $decision->run, DecideRework::MAX_RUNS));

        try {
            return $this->ran($io, $input, $decision);
        } finally {
            // After the hand-over, because the lane hands over an accepted merge of main whose lock is free.
            $decision->running?->release();
            $decision->headLocks?->release();
        }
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

        $remote = $this->remotes->failureOfRemote($input->project, (string) $input->remote);

        // Escaped, because the refusal quotes the remote the operator typed, which can hold "<".
        return null === $remote ? null : 'rework not built: '.OutputFormatter::escape(PushRemoteRefused::because($remote)->getMessage());
    }

    // On every refusal at the run limit, the review budget or the split tier, not only the first, because a stop between the limit's notice and the hand-over leaves it to the next request, which only completes it.
    private function handOverAtTheLimit(SymfonyStyle $io, ReworkRequest $request, ReworkDecision $decision): ?HandedOverTask
    {
        $cause = $decision->handOverCause();

        if (!$cause instanceof OutcomeCause || !$decision->change instanceof OpenChange) {
            return null;
        }

        $task = $this->tasks->numberOf($request->project, $decision->change);

        if (null === $task) {
            $io->writeln(sprintf('not handed over: no build of this install names the task of pull request %d', $request->number));

            return null;
        }

        $buildStep = $this->buildSteps->of($request->project, $task);

        if (null === $buildStep) {
            $io->writeln(sprintf('not handed over: no build step of issue %d is recorded', $task));

            return null;
        }

        return new HandedOverTask($request->project, $task, $cause, $decision->change->id->value, $decision->change->head->hash, $buildStep);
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

    // A failed merge of main after a blocker is at its limit too, because its accepted row lets no later run merge main for it again.
    private function ran(SymfonyStyle $io, ReworkPullRequestInput $input, ReworkDecision $decision): int
    {
        $status = $this->assembled($io, $input, $decision);

        if (Command::SUCCESS === $status || !$decision->blockerMerge instanceof CommitId) {
            return $status;
        }

        $io->writeln('the merge of main after the blocker pushed no head that carries its fix');
        $handOver = $this->handOverAtTheLimit($io, new ReworkRequest($input->project, $input->number), $decision);

        if ($handOver instanceof HandedOverTask) {
            $this->reportedHandOver($io, $handOver);
        }

        return $status;
    }

    // After the accepted line, which keeps its text, so a failure here leaves the decision recorded and says only that no input exists.
    private function assembled(SymfonyStyle $io, ReworkPullRequestInput $input, ReworkDecision $decision): int
    {
        // Because an accepted decision always names its pull request, and one without it has nothing to assemble.
        if (!$decision->change instanceof OpenChange) {
            return Command::SUCCESS;
        }

        try {
            $assembled = $this->input->assemble(new ReworkRequest($input->project, $input->number), $decision->change, $decision);
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ReworkInputNotAssembled $failure) {
            $io->writeln('rework input not assembled: '.$failure->getMessage());

            return Command::FAILURE;
        }

        $io->writeln($this->summaryOf($assembled->rework));

        if ($io->isVerbose()) {
            $io->writeln($this->terminalSafe($this->prompt->textFor($assembled->brief())), OutputInterface::OUTPUT_RAW);
        }

        return $this->built($io, $input, $assembled);
    }

    private function summaryOf(Rework $rework): string
    {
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

    // The task, branch, pull request and head the decision names, never typed or read later, because the decision was made for exactly this head (#4396, D3).
    private function built(SymfonyStyle $io, ReworkPullRequestInput $input, ReworkInput $assembled): int
    {
        $request = new BuildTaskRequest(
            $input->project,
            $assembled->task->number,
            (string) $input->remote,
            $assembled->branch,
            (string) $input->directory,
            (string) $input->image,
            $assembled->sentBack,
            mergeMain: $assembled->rework->mergeMain instanceof MergeMainCause,
            mustContain: $assembled->blockerMerge?->hash,
            headClaim: $assembled->headClaim,
        );

        try {
            $outcome = $this->builds->rework($request, $assembled->task, $assembled->rework);
        } catch (BuildStepNotRecorded|PushRemoteRefused $failure) {
            $io->writeln('rework not built: '.$failure->getMessage());

            return Command::FAILURE;
        }

        // Escaped, because git accepts "<" and ">" in a branch name, which the formatter would read as a tag.
        $reported = $this->reported($io, $outcome, sprintf('rework pushed: the new head is on %s, the branch of pull request %d', OutputFormatter::escape($request->branch), $input->number));

        // Neither a question nor a hold is a pushed head, so the one merge of main failed then too.
        if ($assembled->blockerMerge instanceof CommitId) {
            return $outcome->parked() || $outcome->hold instanceof HoldReason ? Command::FAILURE : $reported;
        }

        if (!$outcome->hold instanceof HoldReason) {
            return $reported;
        }

        // After the failed step's line, because that line stays true: the build job made no commit.
        try {
            $this->holds->hold(new ReworkRequest($input->project, $input->number), $outcome->pullRequestHead ?? $assembled->sentBack, $outcome->hold);
        } catch (HoldNotRecorded $failure) {
            $io->writeln('rework not held: '.OutputFormatter::escape($failure->getMessage()));

            return Command::FAILURE;
        }

        $io->writeln(sprintf('rework held (%s): the head of pull request %d waits for a change outside it until main moves, which releases it into a rework that merges main first', $outcome->hold->value, $input->number));

        return Command::SUCCESS;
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
