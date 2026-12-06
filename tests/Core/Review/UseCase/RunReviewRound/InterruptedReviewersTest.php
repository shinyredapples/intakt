<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Review\UseCase\RunReviewRound\InterruptedReviewers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

#[Group('persistence')]
#[CoversClass(InterruptedReviewers::class)]
#[CoversClass(InterruptedStep::class)]
final class InterruptedReviewersTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testAnInterruptedReviewerWaitsWithItsSessionAndItsInterruption(): void
    {
        $id = $this->interruptOneReviewer();

        $waiting = $this->reviewers()->waiting();

        self::assertEquals([new InterruptedStep($id, 'session-1', 1)], $waiting);
    }

    public function testAQueuedReviewerDoesNotWait(): void
    {
        $this->fixture->start(1);

        self::assertSame([], $this->reviewers()->waiting());
    }

    public function testAResumeQueuesTheReviewersMessageAgain(): void
    {
        $id = $this->interruptOneReviewer();

        $this->reviewers()->resume(new InterruptedStep($id, 'session-1', 1));

        self::assertEquals(new ReviewWithReviewer($id), array_last($this->fixture->bus->messages));
        self::assertCount(2, $this->fixture->bus->messages);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function reviewers(): InterruptedReviewers
    {
        return new InterruptedReviewers($this->fixture->entities, $this->fixture->bus);
    }

    // The agent stores its session and the network goes while it runs, as in OutageInterruptionTest, so the reviewer ends interrupted.
    private function interruptOneReviewer(): string
    {
        $this->fixture->start(1);
        $id = $this->fixture->bus->messages[0]->reviewerId;

        $this->fixture->deliver($this->fixture->bus->messages[0], new EndsMidStep(function () use ($id): void {
            $this->fixture->reviewer($id)->recordAgentSession('session-1', 'claude_code.default');
            $this->fixture->entities->flush();
            $this->fixture->connectivity->answer = Reachability::Offline;
        }));

        return $id;
    }
}
