<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Review\Contract\InterruptedSteps;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsAlias(InterruptedSteps::class)]
final readonly class InterruptedReviewers implements InterruptedSteps
{
    public function __construct(
        private EntityManagerInterface $entities,
        private MessageBusInterface $commands,
    ) {
    }

    #[Override]
    public function waiting(): array
    {
        $reviewers = $this->entities->getRepository(RoundReviewer::class)->findBy(['state' => ReviewerState::Interrupted]);

        return array_values(array_map(static fn (RoundReviewer $reviewer): InterruptedStep => new InterruptedStep($reviewer->id()->toRfc4122(), $reviewer->agentSessionId(), $reviewer->interruptions()), $reviewers));
    }

    // The message a queued reviewer gets, because taking an interrupted reviewer already resumes it on its locked row, with its session and no restart used.
    #[Override]
    public function resume(InterruptedStep $step): void
    {
        $this->commands->dispatch(new ReviewWithReviewer($step->step));
    }
}
