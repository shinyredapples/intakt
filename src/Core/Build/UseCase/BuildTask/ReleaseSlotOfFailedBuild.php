<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\EndedBuilds;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Throwable;

// A listener and not the handler, because only the worker knows when the retries of a build that never started ran out. After the retry listener, because willRetry() is only decided there.
#[AsEventListener(before: SendFailedMessageToFailureTransportListener::class, after: SendFailedMessageForRetryListener::class)]
final readonly class ReleaseSlotOfFailedBuild
{
    public function __construct(
        private EndedBuilds $ended,
        private FinishedClaims $finished,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $claimed = $event->getEnvelope()->getMessage();

        if ($event->willRetry() || !$claimed instanceof BuildClaimedTask) {
            return;
        }

        $notBuilt = $this->notBuiltOf($event->getThrowable());

        // Not released again, because the handler queued the release already and a second one could overtake it.
        if ($notBuilt instanceof ClaimedTaskNotBuilt && !$notBuilt->unreleased instanceof BuildEnd) {
            return;
        }

        try {
            $this->releaseOnce($claimed, $notBuilt?->unreleased);
        }
        // Boundary: logs every failure instead of throwing, because the worker does not catch what a failure listener throws, so it would stop before parking the message.
        catch (Throwable $failure) {
            $this->logger->error('The slot {slot} of the failed build of issue {issue} of project "{project}" could not be released, so it stays held: {reason}', [...get_object_vars($claimed), 'reason' => $failure->getMessage(), 'exception' => $failure]);
        }
    }

    private function notBuiltOf(Throwable $failure): ?ClaimedTaskNotBuilt
    {
        $causes = $failure instanceof HandlerFailedException ? $failure->getWrappedExceptions() : [$failure];
        $notBuilt = array_find($causes, static fn (Throwable $cause): bool => $cause instanceof ClaimedTaskNotBuilt);

        return $notBuilt instanceof ClaimedTaskNotBuilt ? $notBuilt : null;
    }

    // A marked claim is never built again, so the end this delivery kept needs no lock; without a kept end, the delivery that marked the claim released it.
    private function releaseOnce(BuildClaimedTask $claimed, ?BuildEnd $kept): void
    {
        if (!$this->finished->finished($claimed)) {
            $this->endUnlessBuilding($claimed, $kept ?? BuildEnd::NotStarted);

            return;
        }

        if ($kept instanceof BuildEnd) {
            $this->release($claimed, $kept);
        }
    }

    // Under the lock every delivery builds under, so none can start between this check and the mark. Not while another delivery holds it, because that delivery's own end or failure releases the slot.
    private function endUnlessBuilding(BuildClaimedTask $claimed, BuildEnd $end): void
    {
        $lock = $this->locks->createLock(
            BuildClaimedTaskHandler::runLockKeyOf($claimed),
            ttl: null,
            autoRelease: true,
        );

        if (!$lock->acquire(blocking: false)) {
            return;
        }

        try {
            // Again under the lock, because the delivery that held it until now may have ended the claim.
            if (!$this->finished->finished($claimed)) {
                $this->finished->markFinishedWith($claimed, fn () => $this->release($claimed, $end));
            }
        } finally {
            $lock->release();
        }
    }

    private function release(BuildClaimedTask $claimed, BuildEnd $end): void
    {
        $this->ended->release(new SlotClaim($claimed->project, $claimed->issue, $claimed->slot, $claimed->claimedAt), $end);
    }
}
