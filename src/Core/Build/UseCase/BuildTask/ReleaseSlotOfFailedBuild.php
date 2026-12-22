<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\RunningBuildClaims;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\EndedBuilds;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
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
        private RunningBuildClaims $running,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $claimed = $event->getEnvelope()->getMessage();

        if ($event->willRetry() || !$claimed instanceof BuildClaimedTask) {
            return;
        }

        $end = $this->unreleasedEndOf($event->getThrowable());

        if (!$end instanceof BuildEnd) {
            return;
        }

        try {
            $this->releaseUnlessBuilding(new SlotClaim($claimed->project, $claimed->issue, $claimed->slot, $claimed->claimedAt), $end);
        }
        // Boundary: logs every failure instead of throwing, because the worker does not catch what a failure listener throws, so it would stop before parking the message.
        catch (Throwable $failure) {
            $this->logger->error('The slot {slot} of the failed build of issue {issue} of project "{project}" could not be released, so it stays held: {reason}', [...get_object_vars($claimed), 'reason' => $failure->getMessage(), 'exception' => $failure]);
        }
    }

    // Any other failure came before the first step, because the handler wraps whatever a started build threw.
    private function unreleasedEndOf(Throwable $failure): ?BuildEnd
    {
        $causes = $failure instanceof HandlerFailedException ? $failure->getWrappedExceptions() : [$failure];
        $notBuilt = array_find($causes, static fn (Throwable $cause): bool => $cause instanceof ClaimedTaskNotBuilt);

        return $notBuilt instanceof ClaimedTaskNotBuilt ? $notBuilt->unreleased : BuildEnd::NotStarted;
    }

    // A copy of the message can fail for good while the first delivery still builds, whose own end releases the slot.
    private function releaseUnlessBuilding(SlotClaim $claim, BuildEnd $end): void
    {
        if (!$this->running->isRunning($claim)) {
            $this->ended->release($claim, $end);
        }
    }
}
