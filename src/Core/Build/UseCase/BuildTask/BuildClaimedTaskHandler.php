<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Lanes\Contract\ClaimStanding;
use Intakt\Core\Lanes\Contract\HeldClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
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
        private NewestBuildStep $steps,
        private Filesystem $files = new Filesystem(),
    ) {
    }

    // The queue hands a message out again once it was out longer than the transport's redeliver_timeout, which a long build can pass, and acknowledging that copy would delete the row the running worker needs if it dies. So the task's lock is held for the whole run, and a copy that finds it held comes back later (ClaimedBuildStillRunning). A run that ended is marked before the lock is freed, so a copy handed out after it builds nothing; a worker that died marks nothing, so the copy then builds the task once. The claim is checked again under the lock, right before the build, so a release or a removed label during the setup stops it. The outcome is not read here, because every step it names is already in the ledger.
    public function __invoke(BuildClaimedTask $claimed): void
    {
        if (!$this->stillToBuild($claimed) instanceof DateTimeImmutable) {
            return;
        }

        $lock = $this->locks->createLock(
            self::runLockKeyOf($claimed),
            ttl: null,
            autoRelease: true,
        );

        if (!$lock->acquire(blocking: false)) {
            throw ClaimedBuildStillRunning::of($claimed);
        }

        try {
            $revision = $this->stillToBuild($claimed);
            if (!$revision instanceof DateTimeImmutable) {
                return;
            }

            $this->run($claimed, $this->requestFor($claimed, $revision));
        } finally {
            $lock->release();
        }
    }

    // Length-prefixed, so no project name can make the key of another project's task.
    public static function runLockKeyOf(BuildClaimedTask $claimed): string
    {
        return 'build-claimed-task-'.hash('sha256', strlen($claimed->project).':'.$claimed->project.':'.$claimed->issue);
    }

    // A claim whose build already ran, one released while its message waited, or one of a task the work source no longer lists builds nothing: a second run of the same claim would build the task twice, the slot may hold another claim by now, and a task that lost its label is not to be built. The update time of the issue revision the check vouched for, which alone may be built. Impure, because it is asked again under the lock, when any of the three may have changed.
    /**
     * @phpstan-impure
     */
    private function stillToBuild(BuildClaimedTask $claimed): ?DateTimeImmutable
    {
        $context = ['issue' => $claimed->issue, 'project' => $claimed->project, 'slot' => $claimed->slot];

        if ($this->finished->finished($claimed)) {
            $this->logger->info('The build of issue {issue} of project "{project}" in slot {slot} already ran for this claim, so this copy of its message builds nothing.', $context);

            return null;
        }

        $standing = $this->claims->standingOf(new SlotClaim($claimed->project, $claimed->issue, $claimed->slot, $claimed->claimedAt));
        if (ClaimStanding::Unread === $standing) {
            throw ClaimedTaskListingShort::of($claimed);
        }

        if (ClaimStanding::Released === $standing) {
            $this->logger->info('Slot {slot} no longer holds this claim of issue {issue} of project "{project}", so its queued build is not started.', $context);
        }

        if (ClaimStanding::NoLongerEligible === $standing) {
            $this->logger->info('Issue {issue} of project "{project}" is no longer eligible (not listed, or its author or last editor lost write access), so its build is not started; slot {slot} stays held.', $context);
        }

        return $standing instanceof DateTimeImmutable ? $standing : null;
    }

    private function requestFor(BuildClaimedTask $claimed, DateTimeImmutable $revision): BuildTaskRequest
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
            revision: $revision,
        );
    }

    // A fresh folder for every build, because the clone step refuses a folder that exists, and a worker that died during an earlier build of the same task may have left its folder behind.
    private function cloneFolderFor(BuildClaimedTask $claimed): string
    {
        return sprintf('%s/slot-%d-issue-%d-%s', $this->clones, $claimed->slot, $claimed->issue, bin2hex(random_bytes(6)));
    }

    // Marked when the build returned, or stopped or failed after it recorded a step, because the queue never retries a build: a run that stopped stays stopped until the lane claims the task again. A failure before the first step (a transient read in admission, an issue changed since the claim check, a refused first append) leaves no mark and goes back to the queue, which retries it, unless the ledger cannot be read to tell. A refused push stays a stop for good, because a retry is refused the same way.
    private function run(BuildClaimedTask $claimed, BuildTaskRequest $request): void
    {
        $newestBefore = $this->steps->of($claimed->project, $claimed->issue);

        try {
            (void) $this->buildTask->run($request);
        } catch (PushRemoteRefused $refused) {
            $this->markFinished($claimed, $request, $refused);

            throw ClaimedTaskNotBuilt::stopped($claimed, $refused);
        }
        // Boundary: whatever the build threw, because only a step in the ledger tells a run that started from one that never did.
        catch (Throwable $failure) {
            if ($this->recordedNoStep($claimed, $newestBefore, $failure)) {
                $this->removeClone($request);

                throw $failure;
            }

            $this->markFinished($claimed, $request, $failure);

            throw ClaimedTaskNotBuilt::stopped($claimed, $failure);
        }

        // Outside the try, so a mark that could not be written is never taken for a failure of the build.
        $this->markFinished($claimed, $request, null);
    }

    // A ledger that cannot be read after the failure counts as a run that started, because a retry of a run that did record a step would build the task twice: it is marked and fails for good, and its clone is removed with the mark.
    private function recordedNoStep(BuildClaimedTask $claimed, ?string $newestBefore, Throwable $failure): bool
    {
        try {
            return $newestBefore === $this->steps->of($claimed->project, $claimed->issue);
        }
        // Boundary: the ledger read, whatever it threw, because the build's own failure is the one the handler reports.
        catch (Throwable $unread) {
            $this->logger->warning('The ledger could not be read after the build of issue {issue} of project "{project}" failed, so the build counts as started and is not retried: {reason}', ['issue' => $claimed->issue, 'project' => $claimed->project, 'reason' => $unread->getMessage(), 'exception' => $unread, 'failure' => $failure->getMessage()]);

            return false;
        }
    }

    // A mark that cannot be written fails for good with the reason, so the message goes to the failed queue and is not retried: a retry would build the task again. The clone is removed only after the mark, so a worker that dies or throws in the removal leaves a finished build marked.
    private function markFinished(BuildClaimedTask $claimed, BuildTaskRequest $request, ?Throwable $stop): void
    {
        try {
            $this->finished->markFinished($claimed);
        }
        // Boundary: the database write of the mark, whatever it threw, because the build already ran and only the failed queue keeps it from running again.
        catch (Throwable $failure) {
            throw ClaimedTaskNotBuilt::unmarked($claimed, $failure, $stop);
        } finally {
            $this->removeClone($request);
        }
    }

    // The clone is the build's scratch copy: the pushed branch and the ledger keep what the build made, so nothing reads the folder after the run. A folder that cannot be removed is only logged, because its name is random and nothing reads it again.
    private function removeClone(BuildTaskRequest $request): void
    {
        try {
            $this->files->remove($request->directory);
        } catch (IOException $failure) {
            $this->logger->warning('The clone folder {folder} of the build of issue {issue} of project "{project}" could not be removed: {reason}', ['folder' => $request->directory, 'issue' => $request->issue, 'project' => $request->project, 'reason' => $failure->getMessage(), 'exception' => $failure]);
        }
    }
}
