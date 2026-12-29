<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\FinishLanding;

use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Intakt\Core\Git\Contract\BranchNotArchived;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingNotRecorded;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\CatchUpNotRecorded;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\LandingBranches;
use Symfony\Component\Clock\ClockInterface;

// Apart from the landing job, because the next head must not wait for the forge to report the last one, and a push whose turn ended or whose worker died still has to be read back.
#[AsCommandHandler(handles: FinishLanding::class)]
final readonly class FinishLandingHandler
{
    // Past this a failure reaches the failure transport instead of coming back every minute, because by then a person has to see it.
    private const string RETRIED_FOR = '1 hour';

    public function __construct(
        private LandingJobLocks $locks,
        private LandingAttempts $attempts,
        private AttemptRecords $records,
        private LandingSlots $slots,
        private LandingBranches $branches,
        private LandedTask $task,
        private LandedBranch $branch,
        private ClockInterface $clock,
    ) {
    }

    // Not waited for, because two runs would both read the comments before either posts and then both post.
    public function __invoke(FinishLanding $finish): void
    {
        $lock = $this->locks->finishLockOf($finish->project);
        if (!$lock->acquire()) {
            throw LandingUnfinished::whileAnotherRuns($finish->project);
        }

        try {
            $this->finish($finish);
        } finally {
            $lock->release();
        }
    }

    // Read before the try, because a job that never read its attempt cannot tell how old it is, so the transport's own few retries decide.
    private function finish(FinishLanding $finish): void
    {
        $attempt = $this->attemptOf($finish);

        try {
            $attempt = $attempt?->outcome instanceof MainStanding ? $attempt : $this->settled($finish, $attempt);
            if (MainStanding::Landed === $attempt?->outcome && !$attempt->finishedAt instanceof DateTimeImmutable) {
                $this->finishTheLanded($attempt);
            }
        } catch (ForgeRateLimited $limit) {
            throw LandingUnfinished::untilReset($limit, $finish->project, $this->clock->now());
        } catch (Exception|LandingNotRecorded|CatchUpNotRecorded|BranchNotArchived|ChangeNotFound|ForgeReadFailed|ForgeWriteFailed $failed) {
            throw $this->isWorthARetry($finish, $attempt) ? LandingUnfinished::because($failed, $finish->project) : $failed;
        }
    }

    private function attemptOf(FinishLanding $finish): ?LandingAttempt
    {
        return $this->attempts->of(new ChangeHead($finish->project, $finish->change, $finish->head), $finish->main);
    }

    // Read again after the write, because the landing job may have settled the attempt first and its outcome is the one that counts.
    private function settled(FinishLanding $finish, ?LandingAttempt $open): ?LandingAttempt
    {
        if (!$open instanceof LandingAttempt) {
            return null;
        }

        $standing = $this->branches->standingOnMain($open->landing());
        if (MainStanding::Unsettled === $standing) {
            throw LandingUnfinished::whileMainIsUndecided($finish->project);
        }

        $this->slots->inTurnOf($finish->project, fn () => $this->records->settle($open, $standing));

        return $this->attemptOf($finish);
    }

    private function finishTheLanded(LandingAttempt $landed): void
    {
        $this->closeTheTaskOnce($landed);
        $this->branch->deleteOrKeep($landed);
        $this->attempts->finish($landed, $this->clock->now());
    }

    // Recorded also when the forge had closed the task itself, because that close leaves no comment of Intakt's and a retry would close a task a person reopened meanwhile.
    private function closeTheTaskOnce(LandingAttempt $landed): void
    {
        if ($landed->taskDoneAt instanceof DateTimeImmutable) {
            return;
        }

        $this->task->close($landed);
        $this->attempts->markTaskDone($landed, $this->clock->now());
    }

    // Counted from the push while the attempt is open, because a main nobody can read needs a person too; a main that is read and has not moved is no failure and is asked again without a limit.
    private function isWorthARetry(FinishLanding $finish, ?LandingAttempt $lastRead): bool
    {
        $attempt = $this->readAgain($finish) ?? $lastRead;
        $since = $attempt->settledAt ?? $attempt?->recordedAt;

        return $since instanceof DateTimeImmutable && $this->clock->now() < $since->modify('+'.self::RETRIED_FOR);
    }

    // Null when the database fails here too, because a second failure must not hide the one being judged.
    private function readAgain(FinishLanding $finish): ?LandingAttempt
    {
        try {
            return $this->attemptOf($finish);
        } catch (Exception) {
            return null;
        }
    }
}
