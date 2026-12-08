<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Core\Build\UseCase\BuildTask\BuildStepNotRecorded;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteCheck;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteRefused;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;

// Decide, assemble and build one rework, the steps intakt:build:rework and a lane build of a claimed rework share, so both refuse, count and build a rework the same way. Each line it says is the line the command prints.
final readonly class ReworkRun
{
    public function __construct(
        private DecideRework $rework,
        private AssembleReworkInput $input,
        private BuildTask $builds,
        private PushRemoteCheck $remotes,
        private TaskOfChange $tasks,
        private NewestBuildStep $buildSteps,
    ) {
    }

    // Before the decision, because an accepted decision counts a run, and a run that cannot start must not use one up. Unescaped: the caller escapes it for a terminal.
    public function refusalOfRemote(string $project, string $remote): ?string
    {
        $refusal = $this->remotes->failureOfRemote($project, $remote);

        return null === $refusal ? null : 'rework not built: '.PushRemoteRefused::because($refusal)->getMessage();
    }

    // $assembled is called once the input is assembled, before the build, so the command can show the prompt the build is about to use.
    /**
     * @param callable(string): void           $say
     * @param null|callable(ReworkInput): void $assembled
     *
     * @throws BuildStepNotRecorded
     * @throws PushRemoteRefused
     */
    public function run(ReworkBuildRequest $build, callable $say, ?callable $assembled = null): ReworkRunEnd
    {
        $request = $build->rework;

        try {
            $decision = $this->rework->decide($request);
        } catch (ForgeReadFailed|ForgeRateLimited|ReworkNotDecided $failure) {
            $say('rework not decided: '.$failure->getMessage());

            return ReworkRunEnd::stopped();
        }

        if ($decision->refusal instanceof ReworkRefusal) {
            $say(sprintf('rework refused (%s): %s', $decision->refusal->value, $decision->refusal->inWords($request->number, DecideRework::MAX_RUNS)));

            return ReworkRunEnd::stopped($this->handOverAtTheLimit($say, $request, $decision));
        }

        $say(sprintf('rework accepted: run %d of %d', $decision->run, DecideRework::MAX_RUNS));

        // Because an accepted decision always names its pull request, and one without it has nothing to assemble.
        if (!$decision->change instanceof OpenChange) {
            return ReworkRunEnd::nothingToAssemble();
        }

        // After the accepted line, which keeps its text, so a failure here leaves the decision recorded and says only that no input exists.
        try {
            $input = $this->input->assemble($request, $decision->change, $decision->failedChecks);
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ReworkInputNotAssembled $failure) {
            $say('rework input not assembled: '.$failure->getMessage());

            return ReworkRunEnd::stopped();
        }

        $say(sprintf('rework input assembled: %d findings in the act list, %d other reviews, %d failed checks', count($input->rework->actList), count($input->rework->otherReviews), count($input->rework->failedChecks)));

        if (null !== $assembled) {
            $assembled($input);
        }

        // The task, branch and head the decision names, never typed or read later, because the decision was made for exactly this head (#4396, D3).
        $task = new BuildTaskRequest($request->project, $input->task->number, $build->remote, $input->branch, $build->directory, $build->image, $input->head);

        return ReworkRunEnd::built($task, $this->builds->rework($task, $input->task, $input->rework));
    }

    // On every refusal at the limit, not only the first, because a stop between the limit's notice and the hand-over leaves it to the next request, which only completes it.
    /**
     * @param callable(string): void $say
     */
    private function handOverAtTheLimit(callable $say, ReworkRequest $request, ReworkDecision $decision): ?HandedOverTask
    {
        if (ReworkRefusal::RunLimitReached !== $decision->refusal || !$decision->change instanceof OpenChange) {
            return null;
        }

        $task = $this->tasks->numberOf($request->project, $decision->change);

        if (null === $task) {
            $say(sprintf('not handed over: no build of this install names the task of pull request %d', $request->number));

            return null;
        }

        $buildStep = $this->buildSteps->of($request->project, $task);

        if (null === $buildStep) {
            $say(sprintf('not handed over: no build step of issue %d is recorded', $task));

            return null;
        }

        return new HandedOverTask($request->project, $task, OutcomeCause::ReviewCycles, $decision->change->id->value, $decision->change->head->hash, $buildStep);
    }
}
