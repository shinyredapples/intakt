<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// The shared parts a build job resumes through (docs/architecture/network-outages.md): its own job is not built here, so the contract is held on the reviewer step that uses the same session store and lease.
#[Group('persistence')]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[UsesClass(AgentSession::class)]
final class BuildJobResumeContractTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testTheStoredSessionAndTheStepItBelongsToStayAsTheInterruptionLeftThem(): void
    {
        $this->fixture->start(1);
        $id = $this->fixture->bus->messages[0]->reviewerId;
        $leases = $this->fixture->leases($this->fixture->entities);
        $reviewer = $leases->take($id);
        $reviewer->recordAgentSession('session-1', 'claude_code.default');
        $this->fixture->entities->flush();
        $round = $reviewer->round()->id()->toRfc4122();
        $checkout = $reviewer->round()->checkoutRoot();

        $leases->recordInterrupted($reviewer);

        $stored = $this->fixture->reviewer($id);
        self::assertSame(ReviewerState::Interrupted, $stored->state());
        self::assertSame(['session-1', 'claude_code.default'], [$stored->agentSessionId(), $stored->agentSessionAccount()]);
        self::assertSame($round, $stored->round()->id()->toRfc4122());
        self::assertSame($checkout, $stored->round()->checkoutRoot());
    }

    public function testTheResumeUsesTheStoredIdOnItsAccountAndLeavesTheSessionStored(): void
    {
        $this->fixture->start(1);
        $id = $this->fixture->bus->messages[0]->reviewerId;
        $leases = $this->fixture->leases($this->fixture->entities);
        $reviewer = $leases->take($id);
        $reviewer->recordAgentSession('session-1', 'claude_code.default');
        $this->fixture->entities->flush();
        $leases->recordInterrupted($reviewer);
        $agent = new SessionCalls([static fn (): null => null]);

        $this->fixture->deliver($this->fixture->bus->messages[0], $agent);

        self::assertSame('session-1', $agent->sessions[0]->resumedId);
        self::assertSame('claude_code.default', $agent->sessions[0]->account);
        self::assertSame('session-1', $this->fixture->reviewer($id)->agentSessionId());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }
}
