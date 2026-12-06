<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Closure;
use Intakt\Core\Review\Contract\ResumeInterruptedStep;
use Intakt\Core\Review\Infrastructure\ResumedInterruptions;
use Intakt\Core\Review\Infrastructure\StoredInterruptedSteps;
use Intakt\Core\Review\UseCase\ResumeInterruptedStep\ResumeInterruptedStepHandler;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsHandler;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Override;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Carries the resume command to its handler at once, as the unrouted command bus does, so a test sees the ledger row the task's next poll would read; one lock store for every poll, as the workers share one.
final class ResumeFixture implements MessageBusInterface
{
    // Run once before the next resume reaches its handler, so a test can force a second poll or a failed queue into that moment.
    /** @var (Closure(): void)|null */
    public ?Closure $beforeTheNextResume = null;

    private readonly ResumeInterruptedStepHandler $resume;
    private readonly ResumeInterruptedStepsHandler $task;

    public function __construct(RoundFixture $rounds)
    {
        $resumed = new ResumedInterruptions($rounds->ledger());
        $this->resume = new ResumeInterruptedStepHandler($rounds->bus, $resumed, $rounds->entities->getConnection());
        $steps = new StoredInterruptedSteps($rounds->entities, $resumed);
        $this->task = new ResumeInterruptedStepsHandler($steps, $rounds->connectivity, new WatcherLedger($rounds->ledger()), $this, $rounds->clock, new LockFactory(new InMemoryStore()));
    }

    public function poll(): void
    {
        ($this->task)();
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof ResumeInterruptedStep);
        $before = $this->beforeTheNextResume;
        $this->beforeTheNextResume = null;
        if ($before instanceof Closure) {
            $before();
        }
        ($this->resume)($message);

        return new Envelope($message, $stamps);
    }
}
