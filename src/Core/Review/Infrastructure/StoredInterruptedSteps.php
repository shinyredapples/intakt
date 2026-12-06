<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Review\Contract\InterruptedSteps;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Override;

final readonly class StoredInterruptedSteps implements InterruptedSteps
{
    public function __construct(
        private EntityManagerInterface $entities,
        private ResumedInterruptions $resumed,
    ) {
    }

    #[Override]
    public function waiting(): array
    {
        $reviewers = $this->entities->getRepository(RoundReviewer::class)->findBy(['state' => ReviewerState::Interrupted]);
        $steps = array_map(static fn (RoundReviewer $reviewer): InterruptedStep => new InterruptedStep($reviewer->id()->toRfc4122(), $reviewer->agentSessionId(), $reviewer->interruptions()), $reviewers);

        return array_values(array_filter($steps, fn (InterruptedStep $step): bool => !$this->resumed->has($step)));
    }
}
