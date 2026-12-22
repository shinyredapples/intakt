<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\BuildFacts;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Contract\BuildRoutingNotConfigured;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\Decisions;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Contract\TaskKind;
use Intakt\Core\Build\Domain\BugReport;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\RegressionEvidence;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildCloneIsNoFolder;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobEndFailed;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\DeveloperNotOnClaudeCode;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\ObjectIdMalformed;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\RegressionRuns;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use LogicException;
use NoDiscard;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

// Because the build lane calls this for one task at a time, a run stops at the first failed step and never retries it: sending a failure back to the builder is the next task.
final readonly class BuildTask
{
    // Fixed words, because the message of a lock store's failure can name where the store keeps its locks.
    public const string START_NOT_LOCKED = 'the start of the run could not be locked';

    public const string START_BUSY = 'another run of this task is starting';

    public function __construct(
        private TaskAdmission $admission,
        private BuildCheckout $checkout,
        private BuildRouting $routing,
        private RunBuildJob $builds,
        private HandBackCheck $handBacks,
        private PrePushCheck $prePushChecks,
        private PullRequestTextCheck $textChecks,
        private PushStep $pushes,
        private ParkedTasks $parkedTasks,
        private PullRequestStep $pullRequests,
        private Ledger $ledger,
        private PushRemoteCheck $remoteCheck,
        private LockFactory $locks,
        private EarlierBuildJobs $earlierJobs,
        private FileBuildRemainder $remainders,
    ) {
    }

    /**
     * @throws BuildStepNotRecorded
     * @throws PushRemoteRefused
     */
    #[NoDiscard('the outcome says which step the run stopped at')]
    public function run(BuildTaskRequest $request): BuildTaskOutcome
    {
        $this->refuseAnotherRemote($request);

        return $this->started($request, BuildRun::startedFor($request), fn (): ListedIssue|string => $this->admission->taskOf($request));
    }

    // The same steps on the pull request's branch, ending at the push, because the open pull request takes the new head and is the one reworked (#4396, D3).
    /**
     * @throws BuildStepNotRecorded
     * @throws PushRemoteRefused
     */
    #[NoDiscard('the outcome says which step the rework stopped at')]
    public function rework(BuildTaskRequest $request, ListedIssue $task, Rework $rework): BuildTaskOutcome
    {
        $this->refuseAnotherRemote($request);

        return $this->started($request, BuildRun::reworking($request, $rework), fn (): ListedIssue|string => $this->admission->reworkOf($request, $task));
    }

    // Before anything is read, recorded or pushed, because a remote outside the configured repository makes every later step act on two repositories.
    private function refuseAnotherRemote(BuildTaskRequest $request): void
    {
        $refusal = $this->remoteCheck->failureOf($request);

        if (null !== $refusal) {
            throw PushRemoteRefused::because($refusal);
        }
    }

    /**
     * @param Closure(): (ListedIssue|string) $admitted
     *
     * @throws BuildStepNotRecorded
     */
    private function started(BuildTaskRequest $request, BuildRun $run, Closure $admitted): BuildTaskOutcome
    {
        $task = $this->startInOrder($run, $admitted);

        if (!$task instanceof ListedIssue) {
            return new BuildTaskOutcome(BuildStep::Task, $task, null);
        }

        $running = $this->markedRunning($run);

        try {
            return $this->runSteps($request, $run, $task);
        } finally {
            $running?->release();
        }
    }

    // Under a lock of the task from the issue read until its row is recorded, because the task page takes the run whose task row comes last in the ledger as the run started last, so a run that started earlier must not record its task row after a later one; taken without waiting, so a stalled holder never blocks the next run, and a run that cannot take it records its failed task row outside the lock and runs no other step, which is right even when the holder records its task row afterwards, because the page then shows the holder, the run that goes on.
    /**
     * @param Closure(): (ListedIssue|string) $admitted
     *
     * @throws BuildStepNotRecorded
     */
    private function startInOrder(BuildRun $run, Closure $admitted): ListedIssue|string
    {
        $lock = $this->locks->createLock($run->startLockKey(), ttl: null);

        try {
            $failure = $lock->acquire(blocking: false) ? null : self::START_BUSY;
        } catch (ExceptionInterface) {
            $failure = self::START_NOT_LOCKED;
        }

        if (null !== $failure) {
            $this->record($run, EndedStep::of(BuildStep::Task, $failure));

            return $failure;
        }

        try {
            $task = $admitted();
            $this->record($run, EndedStep::of(BuildStep::Task, $task instanceof ListedIssue ? null : $task));

            return $task;
        } finally {
            $lock->release();
        }
    }

    private function record(BuildRun $run, EndedStep $ended): void
    {
        $result = $this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, $run->stepPayload($ended)));

        if (!$result->succeeded()) {
            throw BuildStepNotRecorded::for($run, $ended->step, (string) $result->failure);
        }
    }

    // Shared, because two runs of one task may overlap and each must count; waited for, because only a probe holds it alone, and a probe gives it back at once.
    private function markedRunning(BuildRun $run): ?SharedLockInterface
    {
        $marker = $this->locks->createLock(BuildRun::runLockKeyOf($run->project, $run->task), ttl: null);

        try {
            return $marker->acquireRead(blocking: true) ? $marker : null;
        } catch (ExceptionInterface) {
            // The build goes on unmarked, because the marker only tells others that it runs.
            return null;
        }
    }

    /**
     * @throws BuildStepNotRecorded
     */
    private function runSteps(BuildTaskRequest $request, BuildRun $run, ListedIssue $task): BuildTaskOutcome
    {
        $results = [];
        $steps = $run->stepsAfterTheTask();

        foreach ($steps as $step) {
            $result = match ($step) {
                BuildStep::Mirror => $this->updateMirror($request),
                BuildStep::Clone => $this->makeClone($request),
                BuildStep::BuildJob => $this->runBuildJob($request, $run, $task),
                BuildStep::HandBackCheck => $this->handBacks->check($request, $this->bundleIn($results), $this->builtIn($results)->remainder),
                BuildStep::PrePushCheck => $this->prePushCheck($request, $task, $results),
                BuildStep::Push => $this->push($request, $task, $results),
                BuildStep::PullRequest => $this->pullRequest($request, $results),
            };

            // A local of this run, never a property, because a worker keeps the service between runs.
            $results[$step->value] = $result;

            $asked = AskedQuestion::in($result);

            if ($asked instanceof AskedQuestion) {
                return $this->park($run, $task, $asked);
            }

            $ended = $this->endOf($request, $step, $result);

            $this->record($run, $ended);

            if (null !== $ended->failure) {
                return new BuildTaskOutcome($step, $ended->failure, $task, $run->holdAfter($result));
            }
        }

        return new BuildTaskOutcome(array_last($steps) ?? BuildStep::Task, null, $task);
    }

    private function updateMirror(BuildTaskRequest $request): ?string
    {
        try {
            $this->checkout->updateMirror($request->project, $request->remote);
        } catch (BuildCheckoutFailed $failure) {
            return $failure->getMessage();
        }

        return null;
    }

    private function makeClone(BuildTaskRequest $request): ?string
    {
        try {
            $this->checkout->makeClone($request->project, $request->cloned(), $request->directory);
        } catch (BuildCheckoutFailed|ObjectIdMalformed $failure) {
            return $failure->getMessage();
        }

        return null;
    }

    // The outcome of a job that built, for the hand-back check, or of one that asked an accepted question, for the parking; otherwise the failed step, with the job's stop cause once a job ran, or the failure's text.
    private function runBuildJob(BuildTaskRequest $request, BuildRun $run, ListedIssue $task): BuildJobOutcome|BuildQuestion|EndedStep|string
    {
        $incomplete = $this->incompleteBugQuestion($task);

        if ($incomplete instanceof BuildQuestion) {
            return $incomplete;
        }

        try {
            $outcome = $this->builds->run($this->jobOf($request, $run, $task));
        } catch (BuildRoutingNotConfigured|TierResolutionFailure|DeveloperNotOnClaudeCode|BuildCloneIsNoFolder|JobRefused|IOException $failure) {
            return $failure->getMessage();
        } catch (BuildJobEndFailed $failure) {
            return EndedStep::of(BuildStep::BuildJob, $failure->getMessage(), $failure->stopCause);
        }

        if ($outcome->question instanceof BuildQuestion) {
            return $outcome;
        }

        // The outcome itself, because a rework that left the head unchanged is held on its text; endOf() records only its verdict, stop cause and usage.
        if (!$outcome->built()) {
            return $outcome;
        }

        $notCleared = $this->unpark($run);

        return null === $notCleared ? $outcome : EndedStep::ofBuildJob($notCleared, $outcome);
    }

    /**
     * @param array<string, BuildJobOutcome|BuildQuestion|EndedStep|AcceptedHandBack|PrePushResult|PushedBranch|string|null> $results
     */
    private function bundleIn(array $results): string
    {
        // Never null, because the checks run only after a build job that built, and such a job always hands back a bundle.
        return $this->builtIn($results)->bundle ?? throw new LogicException('the checks run only after a build job that handed back a bundle');
    }

    /**
     * @param array<string, BuildJobOutcome|BuildQuestion|EndedStep|AcceptedHandBack|PrePushResult|PushedBranch|string|null> $results
     */
    private function builtIn(array $results): BuildJobOutcome
    {
        $built = $results[BuildStep::BuildJob->value] ?? null;

        return $built instanceof BuildJobOutcome ? $built : throw new LogicException('the checks and the push run only after a build job that built');
    }

    // The mirror again first, because main can move while the build job runs and the check merges the branch with current main; the text last, so only a head that would otherwise be pushed counts toward its one go-back. The check's result is the step's result, so its row records the check job's seconds and the push gets the regression runs of a passed check.
    /**
     * @param array<string, BuildJobOutcome|BuildQuestion|EndedStep|AcceptedHandBack|PrePushResult|PushedBranch|string|null> $results
     */
    private function prePushCheck(BuildTaskRequest $request, ListedIssue $task, array $results): PrePushResult|string
    {
        $failure = $this->refreshMirror($request);

        if (null !== $failure) {
            return $failure;
        }

        $checked = $this->prePushChecks->resultOf($request, $this->bundleIn($results), TaskKind::fromLabels(new Labels(...$task->labels)));

        return $checked->thenFailedBy(fn (): ?string => $this->textChecks->failureOf($request, $task->body, $this->bodyOf($this->textIn($results))));
    }

    private function refreshMirror(BuildTaskRequest $request): ?string
    {
        try {
            $this->checkout->refreshMirror($request->project, $request->remote);
        } catch (BuildCheckoutFailed $failure) {
            return $failure->getMessage();
        }

        return null;
    }

    /**
     * @param array<string, BuildJobOutcome|BuildQuestion|EndedStep|AcceptedHandBack|PrePushResult|PushedBranch|string|null> $results
     */
    private function textIn(array $results): string
    {
        // Never null, because the checks and the push run only after a build job that built, and such a job always hands back its text.
        return $this->builtIn($results)->pullRequestText ?? throw new LogicException('the checks and the push run only after a build job that handed back its text');
    }

    private function bodyOf(string $text): string
    {
        return trim(explode("\n", $text, 2)[1] ?? '');
    }

    /**
     * @param array<string, BuildJobOutcome|BuildQuestion|EndedStep|AcceptedHandBack|PrePushResult|PushedBranch|string|null> $results
     */
    private function push(BuildTaskRequest $request, ListedIssue $task, array $results): PushedBranch|EndedStep|string
    {
        $change = $this->changeOf($results);

        if (!$change instanceof AcceptedChange) {
            return $change;
        }

        return $this->remainders->filed($request->project, $task, $this->builtIn($results)->remainder) ?? $this->pushes->outcomeOf($request, $change);
    }

    // With the branch the push step returned, because the pull request belongs to exactly the head this run pushed.
    /**
     * @param array<string, BuildJobOutcome|BuildQuestion|EndedStep|AcceptedHandBack|PrePushResult|PushedBranch|string|null> $results
     */
    private function pullRequest(BuildTaskRequest $request, array $results): EndedStep
    {
        $change = $this->changeOf($results);
        $pushed = $results[BuildStep::Push->value] ?? null;

        // Always, because a run stops at its first failed step, so the pull request step runs only after a push that returned its branch, which needs an accepted change; assertions, not branches, keep the class under its complexity limit.
        assert($pushed instanceof PushedBranch);
        assert($change instanceof AcceptedChange);

        return $this->pullRequests->outcomeOf($request, $change, $pushed);
    }

    /**
     * @param array<string, BuildJobOutcome|BuildQuestion|EndedStep|AcceptedHandBack|PrePushResult|PushedBranch|string|null> $results
     */
    private function changeOf(array $results): AcceptedChange|string
    {
        $accepted = $results[BuildStep::HandBackCheck->value] ?? null;
        $text = $this->textIn($results);

        // Never otherwise, because the push and the pull request run only after a hand-back check that accepted the head.
        if (!$accepted instanceof AcceptedHandBack) {
            throw new LogicException('the push and the pull request run only after an accepted hand-back');
        }

        $checked = $results[BuildStep::PrePushCheck->value] ?? null;

        return $this->changeOfText($accepted, $text, $checked instanceof PrePushResult ? $checked->runs : null);
    }

    // The run ends at the build job without recording its step, because park() records it as asked in the transaction that stores the question.
    private function park(BuildRun $run, ListedIssue $task, AskedQuestion $asked): BuildTaskOutcome
    {
        try {
            $this->parkedTasks->park($run, $asked->question, $asked->job);
        } catch (TaskNotParked $notParked) {
            $this->record($run, $asked->job instanceof BuildJobOutcome ? EndedStep::ofBuildJob($notParked->getMessage(), $asked->job) : EndedStep::of(BuildStep::BuildJob, $notParked->getMessage()));

            return new BuildTaskOutcome(BuildStep::BuildJob, $notParked->getMessage(), $task);
        }

        return new BuildTaskOutcome(BuildStep::BuildJob, null, $task);
    }

    // A job that built and a hand-back the check accepted give their result instead of a failure, so their step passed; a job that built after a stop still names its cause, and its usage.
    private function endOf(BuildTaskRequest $request, BuildStep $step, BuildJobOutcome|BuildQuestion|EndedStep|AcceptedHandBack|PrePushResult|PushedBranch|string|null $result): EndedStep
    {
        return match (true) {
            $result instanceof EndedStep => $result,
            $result instanceof PushedBranch => EndedStep::ofPush($request->branch, $result->head),
            // What the job hands back stays untrusted until the hand-back check, so only its verdict, its stop cause and the usage its isolated reader checked reach the ledger.
            $result instanceof BuildJobOutcome => EndedStep::ofBuildJob($result->failure(), $result),
            $result instanceof PrePushResult => EndedStep::ofPrePushCheck($result),
            default => EndedStep::of($step, is_string($result) ? $result : null),
        };
    }

    // The title on the first line and the body after it, as DeveloperPrompt asks the builder to write them; fixed words for a text without a title, because the forge opens no pull request without one.
    private function changeOfText(AcceptedHandBack $accepted, string $text, ?RegressionRuns $runs): AcceptedChange|string
    {
        $title = explode("\n", $text, 2)[0];
        $body = $this->bodyOf($text);

        return '' === trim($title) ? 'the pull request text has no title on its first line' : new AcceptedChange($accepted, new ChangeText(trim($title), $runs instanceof RegressionRuns ? new RegressionEvidence($runs)->addedTo($body) : $body));
    }

    // Asked before the build job runs, because a bug without its four parts has no failing test to write first and the builder would guess it.
    private function incompleteBugQuestion(ListedIssue $task): ?BuildQuestion
    {
        if (TaskKind::Bug !== TaskKind::fromLabels(new Labels(...$task->labels))) {
            return null;
        }

        $missing = BugReport::fromBody($task->body)->missingParts();

        return [] === $missing ? null : BuildQuestion::forMissingBugParts($missing);
    }

    // The earlier jobs read just before this one starts, so the per-task total counts every job the ledger holds for the task by then.
    private function jobOf(BuildTaskRequest $request, BuildRun $run, ListedIssue $task): BuildJob
    {
        // No paths and no setback, because a build has no file forecast and the rework, the only earlier round it knows, goes into the brief.
        $labels = new Labels(...$task->labels);
        $choice = $this->routing->tierFor($request->project, BuildFacts::fromLabels($labels, new Paths()));
        $brief = new BuildBrief($task->title."\n\n".$task->body, new Decisions(), $run->rework, TaskKind::fromLabels($labels));

        return new BuildJob($request->project, $request->directory, $request->branch, $brief, $choice->tier, $request->image, $this->earlierJobs->of($run));
    }

    // Cleared once a later build job built, because the question an earlier one asked no longer says where the task stands.
    private function unpark(BuildRun $run): ?string
    {
        try {
            $this->parkedTasks->clear($run);
        } catch (ParkedTaskNotCleared $notCleared) {
            return $notCleared->getMessage();
        }

        return null;
    }
}
