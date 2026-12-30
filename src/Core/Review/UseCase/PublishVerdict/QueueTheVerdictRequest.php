<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\Contract\ProtectedClass;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictNeed;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict as ReviewerAnswer;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Workflow\Attribute\AsCompletedListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

// On the receive transition, which runs inside the transaction that stores the verdict, so the request is queued with it or not at all and the forge is written later in a worker. Only the code lane, because the Technical writer reads no protected part, and only a handed-over head, because the loop asks the owner for its own.
#[AsCompletedListener(workflow: 'reviewer', transition: 'receive')]
final readonly class QueueTheVerdictRequest
{
    public function __construct(
        private HandedOverChanges $handed,
        private MessageBusInterface $commands,
        #[Target('stored')]
        private SerializerInterface $serializer,
    ) {
    }

    /**
     * @param CompletedEvent<object> $event
     */
    public function __invoke(CompletedEvent $event): void
    {
        $reviewer = $event->getSubject();
        // No stored verdict only where a test moves the workflow by hand, because ReviewerMoves stores it before the transition.
        if (!$reviewer instanceof RoundReviewer || null === $reviewer->verdictJson() || ReviewLane::Code !== ReviewLane::ofRole($reviewer->roleName())) {
            return;
        }

        $verdict = $this->serializer->deserialize($reviewer->verdictJson(), ReviewerAnswer::class, JsonEncoder::FORMAT)->toVerdict();
        $need = $this->needShownBy($verdict);
        $round = $reviewer->round();

        if (!$need instanceof VerdictNeed || !$this->handed->isHandedToIntakt($round->project(), $round->change())) {
            return;
        }

        $this->commands->dispatch(new AskAboutVerdict($round->id()->toRfc4122(), $round->identity()->commits->head, $need, $reviewer->roleName(), $verdict->protected_reason));
    }

    // Nothing from Intakt's own failure verdicts, because no reviewer judged the head there, so the decision stays with whoever else asks. No class counts as loosening, and whether the head is protected is read later, because git must not run inside this transaction.
    private function needShownBy(Verdict $verdict): ?VerdictNeed
    {
        if ($verdict->isFailedReview()) {
            return null;
        }

        return match ($verdict->protected) {
            ProtectedClass::Loosens => VerdictNeed::LooseningClass,
            null => VerdictNeed::MissingClass,
            ProtectedClass::Tightens, ProtectedClass::Neutral => null,
        };
    }
}
