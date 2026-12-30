<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Attribute\AsCompletedListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

// On the receive transition, which runs inside the transaction that stores the verdict, so the request is queued with it or not at all and the forge is written later in a worker. Only a handed-over head, because the loop asks the owner for its own.
#[AsCompletedListener(workflow: 'reviewer', transition: 'receive')]
final readonly class QueueTheVerdictRequest
{
    public function __construct(
        private HandedOverChanges $handed,
        private MessageBusInterface $commands,
        private VerdictNeeds $needs,
    ) {
    }

    /**
     * @param CompletedEvent<object> $event
     */
    public function __invoke(CompletedEvent $event): void
    {
        $reviewer = $event->getSubject();
        $request = $reviewer instanceof RoundReviewer ? $this->needs->requestOf($reviewer) : null;

        if ($request instanceof AskAboutVerdict && $this->handed->isHandedToIntakt($reviewer->round()->project(), $reviewer->round()->change())) {
            $this->commands->dispatch($request);
        }
    }
}
