<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Closure;
use Intakt\Core\Lanes\Domain\JudgedRedRun;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Review\Contract\RedCiCause;
use Intakt\Core\Review\Contract\RedCiSentBack;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;

// The excerpt rides along only when the forge's workflow scan cleared the head, because a Developer controls its branch's workflow and could make a job print what it reaches: docs/design/05-architecture/14-threat-model.md#ci-log-excerpts
final readonly class SendBackRedCi
{
    public function __construct(
        private FailedJobs $jobs,
        private ReviewLaneHeads $heads,
        private Ledger $ledger,
        private ChangeRequests $requests,
        private PublicationHolds $publications,
        #[Target('stored')]
        private SerializerInterface $serializer,
        private LoggerInterface $logger,
        private RetryTransientCi $retry,
        private MainAtCiRun $main,
    ) {
    }

    // The head leaves the queue and its record is appended in one transaction, so a send-back is never half done; a head whose count or whose main could not be read, or whose record the ledger refused, stays queued and due, and the next turn sends it back. True when the head waits on a rerun of its failed jobs instead.
    public function __invoke(ReviewLaneHead $red, int $look, CiState $ci): bool
    {
        $cause = CiRunState::Cancelled === $ci->decidingState() ? RedCiCause::CiCancelled : RedCiCause::CiFailed;
        $failedJobs = $this->failedJobsOf($red, $ci);
        if (!$failedJobs instanceof FailedJobsResult) {
            return false;
        }

        // Only a failed run, because a cancelled one shows no failure to classify, and its own path reads it again.
        $rerun = RedCiCause::CiFailed === $cause ? ($this->retry)($red, $look, $failedJobs) : RerunDecision::GoesBack;
        if (RerunDecision::GoesBack !== $rerun) {
            return RerunDecision::Waits === $rerun;
        }

        $containedMain = $this->containedMain($red, $ci);
        if (null !== $containedMain) {
            $run = new JudgedRedRun($cause, $failedJobs, $containedMain);
            $this->withPublicationsHeld($red, fn (): bool => $this->sentBackAtomically($red, $look, fn (): RedCiSentBack => $this->recordOf($red, $run)));
        }

        return false;
    }

    private function failedJobsOf(ReviewLaneHead $red, CiState $ci): ?FailedJobsResult
    {
        try {
            return $this->jobs->resultOf($red->project, new ChangeId($red->change), $ci);
        } catch (ChangeNotFound|ForgeReadFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Could not count the failed CI jobs of a red head, so it stays queued and the next turn sends it back.', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head, 'reason' => $failure->getMessage()]);

            return null;
        }
    }

    // Null when it cannot be read, because either guess would decide the review cycle count.
    private function containedMain(ReviewLaneHead $red, CiState $ci): ?bool
    {
        try {
            return $this->main->wasHeldBy($red, $ci);
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Could not tell whether a red head contained main when its CI ran, so it stays queued and the next turn sends it back.', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head, 'reason' => $failure->getMessage()]);

            return null;
        }
    }

    private function recordOf(ReviewLaneHead $red, JudgedRedRun $run): RedCiSentBack
    {
        return new RedCiSentBack($red->project, $red->change, $red->head, $run->failedJobs->count, $this->requests->publishedRequests($red->project, $red->change), $run->cause, $run->failedJobs->excerpt, $run->containedMain);
    }

    /** @param Closure(): RedCiSentBack $record */
    private function sentBackAtomically(ReviewLaneHead $red, int $look, Closure $record): bool
    {
        return $this->heads->atomically(fn (): bool => $this->heads->sendBack($red, $look) && $this->recorded($record()));
    }

    // With the requests for changes published so far, read in the transaction that writes the row, so the cycle count places the send-back after exactly those.
    private function recorded(RedCiSentBack $sentBack): bool
    {
        $payload = $this->serializer->serialize($sentBack, JsonEncoder::FORMAT);
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::RedCiSentBack, $payload, $sentBack->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The send-back of a red head was not recorded, so the head stays queued and the next turn sends it back.', ['project' => $sentBack->project, 'change' => $sentBack->change, 'head' => $sentBack->head, 'reason' => $recorded->failure]);
        }

        return $recorded->succeeded();
    }

    // Held from the read of the published requests for changes through the commit, because a request published in between would reset the free send-backs before this one while the row places it after; not waited for, so a head whose publication is on the way stays queued and due, and the next turn counts that request.
    private function withPublicationsHeld(ReviewLaneHead $red, Closure $sendBack): void
    {
        $lock = $this->publications->tryToHold($red->project, $red->change);
        if (!$lock instanceof LockInterface) {
            $this->logger->info('A verdict of the change is being published, so its red head stays queued and the next turn sends it back.', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head]);

            return;
        }

        try {
            $sendBack();
        } finally {
            $lock->release();
        }
    }
}
