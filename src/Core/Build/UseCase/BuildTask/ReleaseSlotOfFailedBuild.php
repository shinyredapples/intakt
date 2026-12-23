<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\ClaimedBuilds;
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
        private ClaimedBuilds $builds,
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
            $this->logger->error('The slot {slot} of the failed build of issue {issue} of project "{project}" could not be released, so it stays held until the check for stranded claims: {reason}', [...get_object_vars($claimed), 'reason' => $failure->getMessage(), 'exception' => $failure]);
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
        $claim = new SlotClaim($claimed->project, $claimed->issue, $claimed->slot, $claimed->claimedAt);

        if (!$this->builds->hasEnded($claim)) {
            $this->builds->unlessBuilding($claim, fn () => $this->builds->endWith($claim, fn () => $this->ended->release($claim, $kept ?? BuildEnd::NotStarted)));

            return;
        }

        if ($kept instanceof BuildEnd) {
            $this->ended->release($claim, $kept);
        }
    }
}
