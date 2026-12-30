<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\ClaimStanding;
use Intakt\Core\Lanes\Contract\EndedBuilds;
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
        private ClaimRunLock $running,
        private EndedBuilds $ended,
        private DeployReviewAdmission $deploys,
        private Filesystem $files = new Filesystem(),
    ) {
    }

    // A long build can outlast the transport's redeliver_timeout, and acknowledging the copy handed out then would delete the row the running worker needs if it dies. So the task's lock is held for the whole run, and a copy that finds it held comes back later.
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

        // The claim's marker too, taken before the check under the lock, so a deploy that finds it free knows this build has not passed that check yet.
        try {
            $this->running->whileRunning($this->slotClaimOf($claimed), function () use ($claimed): void {
                $this->holdBackWhileADeployRuns($claimed);
                $this->buildIfStillToBuild($claimed);
            });
        } finally {
            $lock->release();
        }
    }

    // Length-prefixed, so no project name can make the key of another project's task.
    public static function runLockKeyOf(BuildClaimedTask $claimed): string
    {
        return 'build-claimed-task-'.hash('sha256', strlen($claimed->project).':'.$claimed->project.':'.$claimed->issue);
    }

    // A claim already built, released, or of a task no longer eligible builds nothing. Returns the vouched revision's update time; impure, because it is asked again under the lock.
    /**
     * @phpstan-impure
     */
    private function stillToBuild(BuildClaimedTask $claimed): ?DateTimeImmutable
    {
        $context = ['issue' => $claimed->issue, 'project' => $claimed->project, 'slot' => $claimed->slot];

        if ($this->finished->finished($claimed)) {
            $this->logger->info('The build of issue {issue} of project "{project}" in slot {slot} already ended for this claim, so this copy of its message builds nothing.', $context);

            return null;
        }

        $standing = $this->claims->standingOf($this->slotClaimOf($claimed));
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

    private function slotClaimOf(BuildClaimedTask $claimed): SlotClaim
    {
        return new SlotClaim($claimed->project, $claimed->issue, $claimed->slot, $claimed->claimedAt);
    }

    // Asked with the claim's marker already taken, so either the deploy's final idle read sees the marker or this finds the round-start lock busy or the mark closed. The build runs after the call, never inside it, because that lock must not be held for a whole build.
    private function holdBackWhileADeployRuns(BuildClaimedTask $claimed): void
    {
        try {
            $this->deploys->startWhileOpen(static fn (): null => null);
        } catch (ReviewAdmissionClosed $closed) {
            throw ClaimedBuildHeldBack::because($claimed, $closed);
        }
    }

    private function buildIfStillToBuild(BuildClaimedTask $claimed): void
    {
        // Read before the check, so none of this handler's reads sits between the check and the build.
        $newestBefore = $this->steps->of($claimed->project, $claimed->issue);
        $revision = $this->stillToBuild($claimed);
        if (!$revision instanceof DateTimeImmutable) {
            return;
        }

        $this->run($claimed, $this->requestFor($claimed, $revision), $newestBefore);
    }

    private function requestFor(BuildClaimedTask $claimed, DateTimeImmutable $revision): BuildTaskRequest
    {
        $repository = $this->repositories->nameOf($claimed->project) ?? throw ClaimedProjectNotConfigured::withoutRepository($claimed);
        $image = $this->images[$claimed->project] ?? throw ClaimedProjectNotConfigured::withoutImage($claimed);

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

    // A fresh folder per build, because the clone step refuses an existing one, which a dead worker may have left.
    private function cloneFolderFor(BuildClaimedTask $claimed): string
    {
        return sprintf('%s/slot-%d-issue-%d-%s', $this->clones, $claimed->slot, $claimed->issue, bin2hex(random_bytes(6)));
    }

    // Marked when the build returned, or failed after a step, because the queue never retries a build. A failure before the first step leaves no mark and is retried; a refused push stops for good. Every end is released before its mark, so a worker killed between the two leaves a queued release, never a marked build that nothing releases.
    private function run(BuildClaimedTask $claimed, BuildTaskRequest $request, ?string $newestBefore): void
    {
        try {
            $outcome = $this->buildTask->run($request);
        } catch (PushRemoteRefused $refused) {
            $stop = $this->releaseSlot($claimed, BuildEnd::NotStarted, ClaimedTaskNotBuilt::refused($claimed, $refused));
            $this->markFinished($claimed, $request, $stop);

            throw $stop;
        }
        // Boundary: whatever the build threw, because only a step in the ledger tells a run that started from one that never did.
        catch (Throwable $failure) {
            $noStep = $this->recordedNoStep($claimed, $newestBefore);
            if (true === $noStep) {
                $this->removeClone($request);

                throw $failure;
            }

            $stop = $this->releaseSlot($claimed, BuildEnd::Failed, ClaimedTaskNotBuilt::stopped($claimed, $failure, $noStep instanceof Throwable ? $noStep : null));
            $this->markFinished($claimed, $request, $stop);

            throw $stop;
        }

        // Outside the try, so a release or a mark that could not be written is never taken for a failure of the build.
        $kept = $this->releaseSlot($claimed, $this->endOf($outcome), null);
        $this->markFinished($claimed, $request, $kept);

        if ($kept instanceof ClaimedTaskNotBuilt) {
            throw $kept;
        }
    }

    // Returned instead of thrown, because the mark still has to be written; the failed message's listener then tries the release again with the end the failure keeps.
    /**
     * @return ($stop is null ? ClaimedTaskNotBuilt|null : ClaimedTaskNotBuilt)
     */
    private function releaseSlot(BuildClaimedTask $claimed, BuildEnd $end, ?ClaimedTaskNotBuilt $stop): ?ClaimedTaskNotBuilt
    {
        try {
            $this->ended->release($this->slotClaimOf($claimed), $end);
        }
        // Boundary: the send of the release, whatever it threw, because a retry of the message would build nothing and leave the slot held.
        catch (Throwable $failure) {
            return $stop?->withItsSlotKept($end, $failure) ?? ClaimedTaskNotBuilt::keepingItsSlot($claimed, $end, $failure);
        }

        return $stop;
    }

    // An unwritten mark fails for good, because a retry would build again. The clone goes after the mark, so a worker dying in the removal leaves the build marked.
    private function markFinished(BuildClaimedTask $claimed, BuildTaskRequest $request, ?ClaimedTaskNotBuilt $stop): void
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

    // An unreadable ledger counts as a started run, because retrying one that recorded a step would build the task twice; its read failure is returned.
    private function recordedNoStep(BuildClaimedTask $claimed, ?string $newestBefore): bool|Throwable
    {
        try {
            return $newestBefore === $this->steps->of($claimed->project, $claimed->issue);
        }
        // Boundary: the ledger read, whatever it threw, because the build's failure is the one reported.
        catch (Throwable $unread) {
            $this->logger->warning('Unreadable ledger after the failed build of issue {issue} of project "{project}", so it is not retried: {reason}', ['issue' => $claimed->issue, 'project' => $claimed->project, 'reason' => $unread->getMessage(), 'exception' => $unread]);

            return $unread;
        }
    }

    // The pushed branch and the ledger keep what the build made; a folder that cannot be removed is only logged, because its name is random.
    private function removeClone(BuildTaskRequest $request): void
    {
        try {
            $this->files->remove($request->directory);
        } catch (IOException $failure) {
            $this->logger->warning('The clone folder {folder} of the build of issue {issue} of project "{project}" could not be removed: {reason}', ['folder' => $request->directory, 'issue' => $request->issue, 'project' => $request->project, 'reason' => $failure->getMessage(), 'exception' => $failure]);
        }
    }

    private function endOf(BuildTaskOutcome $outcome): BuildEnd
    {
        return match (true) {
            $outcome->parked() => BuildEnd::Asked,
            $outcome->failed() => BuildEnd::Failed,
            default => BuildEnd::Pushed,
        };
    }
}
