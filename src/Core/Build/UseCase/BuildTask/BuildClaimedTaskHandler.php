<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkBuildRequest;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRequest;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRun;
use Intakt\Core\Lanes\Contract\ClaimStanding;
use Intakt\Core\Lanes\Contract\HeldClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Throwable;

// The same use case intakt:build:task runs, so a build the lane starts records its steps in the ledger exactly as one started by hand.
#[AsCommandHandler(handles: BuildClaimedTask::class)]
final readonly class BuildClaimedTaskHandler
{
    /**
     * @param array<string, string> $images
     */
    public function __construct(
        private BuildTask $buildTask,
        private ConfiguredRepositories $repositories,
        // The review job's image, because it is the project image with the job tools the build job runs too.
        #[Autowire(param: ReviewServices::JOB_IMAGES)]
        private array $images,
        #[Autowire(param: BuildServices::CLONES_DIRECTORY)]
        private string $clones,
        private LockFactory $locks,
        private LoggerInterface $logger,
        private HeldClaims $claims,
        private FinishedClaims $finished,
        private ReworkRun $reworks,
        private NewestBuildStep $steps,
    ) {
    }

    // The queue hands a message out again once it was out longer than the transport's redeliver_timeout, which a long build can pass, and acknowledging that copy would delete the row the running worker needs if it dies. So the task's lock is held for the whole run, and a copy that finds it held comes back later (ClaimedBuildStillRunning). A run that ended is marked before the lock is freed, so a copy handed out after it builds nothing; a worker that died marks nothing, so the copy then builds the task once. The claim is checked again under the lock, right before the build, so a release or a removed label during the setup stops it. The outcome is not read here, because every step it names is already in the ledger.
    public function __invoke(BuildClaimedTask $claimed): void
    {
        if (!$this->stillToBuild($claimed)) {
            return;
        }

        $request = $this->requestFor($claimed);
        $lock = $this->locks->createLock(
            self::runLockKeyOf($claimed),
            ttl: null,
            autoRelease: true,
        );

        if (!$lock->acquire(blocking: false)) {
            throw ClaimedBuildStillRunning::of($claimed);
        }

        try {
            if (!$this->stillToBuild($claimed)) {
                return;
            }

            $this->run($claimed, $request);
        } finally {
            $lock->release();
        }
    }

    // Length-prefixed, so no project name can make the key of another project's task.
    public static function runLockKeyOf(BuildClaimedTask $claimed): string
    {
        return 'build-claimed-task-'.hash('sha256', strlen($claimed->project).':'.$claimed->project.':'.$claimed->issue);
    }

    // A claim whose build already ran, one released while its message waited, or one of a task the work source no longer lists builds nothing: a second run of the same claim would build the task twice, the slot may hold another claim by now, and a task that lost its label is not to be built. Impure, because it is asked again under the lock, when any of the three may have changed.
    /**
     * @phpstan-impure
     */
    private function stillToBuild(BuildClaimedTask $claimed): bool
    {
        $context = ['issue' => $claimed->issue, 'project' => $claimed->project, 'slot' => $claimed->slot];

        if ($this->finished->finished($claimed)) {
            $this->logger->info('The build of issue {issue} of project "{project}" in slot {slot} already ran for this claim, so this copy of its message builds nothing.', $context);

            return false;
        }

        $standing = $this->claims->standingOf(new SlotClaim($claimed->project, $claimed->issue, $claimed->slot, $claimed->claimedAt));
        if (ClaimStanding::Unread === $standing) {
            throw ClaimedTaskListingShort::of($claimed);
        }

        if (ClaimStanding::Released === $standing) {
            $this->logger->info('Slot {slot} no longer holds this claim of issue {issue} of project "{project}", so its queued build is not started.', $context);
        }

        if (ClaimStanding::NoLongerEligible === $standing) {
            $this->logger->info('The work source no longer lists issue {issue} of project "{project}", so its build is not started and slot {slot} is given back.', $context);
        }

        return ClaimStanding::Held === $standing;
    }

    private function requestFor(BuildClaimedTask $claimed): BuildTaskRequest
    {
        $repository = $this->repositories->nameOf($claimed->project) ?? throw ClaimedTaskNotBuilt::withoutRepository($claimed);
        $image = $this->images[$claimed->project] ?? throw ClaimedTaskNotBuilt::withoutImage($claimed);

        return new BuildTaskRequest(
            $claimed->project,
            $claimed->issue,
            'https://github.com/'.$repository,
            $claimed->branch(),
            $this->cloneFolderFor($claimed),
            $image,
        );
    }

    // A fresh folder for every build, because the clone step refuses a folder that exists, and a worker that died during an earlier build of the same task may have left its folder behind.
    private function cloneFolderFor(BuildClaimedTask $claimed): string
    {
        return sprintf('%s/slot-%d-issue-%d-%s', $this->clones, $claimed->slot, $claimed->issue, bin2hex(random_bytes(6)));
    }

    // Marked when the build returned or stopped, or failed after it recorded a step, because the queue never retries a build: a run that stopped stays stopped until the lane claims the task again. A failure before the first step (a transient read in admission) leaves no mark and goes back to the queue, which retries it.
    private function run(BuildClaimedTask $claimed, BuildTaskRequest $request): void
    {
        $newestBefore = $this->steps->of($claimed->project, $claimed->issue);

        try {
            $this->build($claimed, $request);
            $this->finished->markFinished($claimed);
        } catch (BuildStepNotRecorded|PushRemoteRefused $failure) {
            $this->finished->markFinished($claimed);

            throw ClaimedTaskNotBuilt::stopped($claimed, $failure);
        }
        // Boundary: whatever the build threw, because only a step in the ledger tells a run that started from one that never did.
        catch (Throwable $failure) {
            if ($newestBefore === $this->steps->of($claimed->project, $claimed->issue)) {
                throw $failure;
            }

            $this->finished->markFinished($claimed);

            throw ClaimedTaskNotBuilt::stopped($claimed, $failure);
        } finally {
            // The clone is the build's scratch copy: the pushed branch and the ledger keep what the build made, so nothing reads the folder after the run.
            new Filesystem()->remove($request->directory);
        }
    }

    // A claim with a pull request is a rework of it, decided, counted and built on its branch exactly as intakt:build:rework does, because a fresh run's admission refuses a pull request this install opened. A refused rework builds nothing and says why in the log.
    /**
     * @throws BuildStepNotRecorded
     * @throws PushRemoteRefused
     */
    private function build(BuildClaimedTask $claimed, BuildTaskRequest $request): void
    {
        if (null === $claimed->pullRequest) {
            (void) $this->buildTask->run($request);

            return;
        }

        $context = ['issue' => $claimed->issue, 'project' => $claimed->project, 'slot' => $claimed->slot, 'pull_request' => $claimed->pullRequest];
        $refusal = $this->reworks->refusalOfRemote($claimed->project, $request->remote);

        if (null !== $refusal) {
            $this->logger->warning('The rework of pull request {pull_request} (issue {issue} of project "{project}", slot {slot}) was not started: {refusal}', [...$context, 'refusal' => $refusal]);

            return;
        }

        $end = $this->reworks->run(
            new ReworkBuildRequest(new ReworkRequest($claimed->project, $claimed->pullRequest), $request->remote, $request->directory, $request->image),
            fn (string $line) => $this->logger->info('Rework of pull request {pull_request} (issue {issue} of project "{project}", slot {slot}): {line}', [...$context, 'line' => $line]),
            // Nothing to show, because a lane build has no terminal to preview the prompt on.
            static function (): void {},
        );

        if (!$end->outcome instanceof BuildTaskOutcome) {
            $this->logger->warning('The rework of pull request {pull_request} (issue {issue} of project "{project}", slot {slot}) built nothing; the lines before say why.', $context);
        }
    }
}
