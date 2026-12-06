<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Review\Contract\ResumeInterruptedStep;
use Intakt\Core\Review\Infrastructure\ResumedInterruptions;
use Intakt\Core\Review\Infrastructure\StoredInterruptedSteps;
use Intakt\Core\Review\UseCase\ResumeInterruptedStep\ResumeInterruptedStepHandler;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedSteps;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsHandler;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Carries the resume command to its handler at once, as the unrouted command bus does, so a test sees the ledger row the task's next poll would read.
final class ResumeFixture implements MessageBusInterface
{
    private readonly ResumeInterruptedStepHandler $resume;

    public function __construct(private readonly RoundFixture $rounds)
    {
        $this->resume = new ResumeInterruptedStepHandler($rounds->bus, new ResumedInterruptions($rounds->ledger()));
    }

    public function poll(): void
    {
        $steps = new StoredInterruptedSteps($this->rounds->entities, new ResumedInterruptions($this->rounds->ledger()));
        $handler = new ResumeInterruptedStepsHandler($steps, $this->rounds->connectivity, new WatcherLedger($this->rounds->ledger()), $this, $this->rounds->clock);

        $handler(new ResumeInterruptedSteps());
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof ResumeInterruptedStep);
        ($this->resume)($message);

        return new Envelope($message, $stamps);
    }
}
