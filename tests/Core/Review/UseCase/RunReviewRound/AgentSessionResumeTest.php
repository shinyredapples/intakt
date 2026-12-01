<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\AgentSessionNotFound;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewerTransition;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMoves;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(AgentSession::class)]
#[CoversClass(AgentSessionNotFound::class)]
#[UsesClass(ReviewerMoves::class)]
#[UsesClass(RoundLedger::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(ReviewerState::class)]
#[UsesClass(ReviewerTransition::class)]
final class AgentSessionResumeTest extends KernelTestCase
{
    private const string ACCOUNT = 'claude_code.default';

    private RoundFixture $fixture;

    public function testTheSessionIdIsStoredWhileTheAgentStillRuns(): void
    {
        $this->fixture->start(1);
        $id = $this->fixture->bus->messages[0]->reviewerId;
        $storedMidCall = null;

        $this->fixture->deliver($this->fixture->bus->messages[0], new SessionCalls([function (AgentSession $session) use ($id, &$storedMidCall): void {
            $session->on(new Account(Provider::ClaudeCode, Account::DEFAULT))->record('session-1');
            $stored = $this->fixture->reviewer($id);
            $storedMidCall = [$stored->agentSessionId(), $stored->agentSessionAccount()];
        }]));

        self::assertSame(['session-1', self::ACCOUNT], $storedMidCall);
    }

    public function testAResumeCarriesTheAccountThatStoredTheSession(): void
    {
        $this->interruptedReviewerId();
        $agent = new SessionCalls([static fn (): null => null]);

        $this->fixture->deliver($this->fixture->bus->messages[0], $agent);

        self::assertSame(self::ACCOUNT, $agent->sessions[0]->account);
    }

    public function testAFirstAttemptStartsANewSession(): void
    {
        $this->fixture->start(1);
        $agent = new SessionCalls([static fn (): null => null]);

        $this->fixture->deliver($this->fixture->bus->messages[0], $agent);

        self::assertFalse($agent->sessions[0]->resumes());
    }

    public function testAnInterruptedReviewerResumesItsStoredSessionWhenItsMessageComesAgain(): void
    {
        $id = $this->interruptedReviewerId();
        $agent = new SessionCalls([static fn (): null => null]);

        $this->fixture->deliver($this->fixture->bus->messages[0], $agent);

        self::assertSame('session-1', $agent->sessions[0]->resumedId);
        self::assertSame(ReviewerState::Verdict, $this->fixture->reviewer($id)->state());
        self::assertFalse($this->fixture->reviewer($id)->hasRestarted());
    }

    public function testAResumeWhoseSessionIsGoneStartsANewAttemptAndUsesTheOneRetry(): void
    {
        $id = $this->interruptedReviewerId();
        $agent = new SessionCalls([
            static fn (): never => throw AgentSessionNotFound::onResume(),
            static fn (AgentSession $session) => $session->record('session-2'),
        ]);

        $this->fixture->deliver($this->fixture->bus->messages[0], $agent);

        $stored = $this->fixture->reviewer($id);
        self::assertSame([true, false], [$agent->sessions[0]->resumes(), $agent->sessions[1]->resumes()]);
        self::assertSame(ReviewerState::Verdict, $stored->state());
        self::assertTrue($stored->hasRestarted());
        self::assertSame('session-2', $stored->agentSessionId());
        self::assertNotContains(LedgerEventKind::OutageBegan, array_slice($this->fixture->ledgerKinds(), -3));
    }

    public function testASessionGoneAfterTheOneRetryWasUsedBlocksTheReviewer(): void
    {
        $id = $this->interruptedAfterARestartId();
        $agent = new SessionCalls([static fn (): never => throw AgentSessionNotFound::onResume()]);

        $this->fixture->deliver($this->fixture->bus->messages[0], $agent);

        $stored = $this->fixture->reviewer($id);
        self::assertCount(1, $agent->sessions);
        self::assertSame(ReviewerState::Blocked, $stored->state());
        self::assertSame('the agent session was gone on resume after the reviewer had already started over', $stored->failure());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function interruptedReviewerId(): string
    {
        return $this->interruptedAfter(static fn (): null => null);
    }

    private function interruptedAfterARestartId(): string
    {
        return $this->interruptedAfter(static fn (RoundReviewer $reviewer) => $reviewer->recordRestart());
    }

    /**
     * @param Closure(RoundReviewer): void $before
     */
    private function interruptedAfter(Closure $before): string
    {
        $this->fixture->start(1);
        $id = $this->fixture->bus->messages[0]->reviewerId;
        $leases = $this->fixture->leases($this->fixture->entities);
        $reviewer = $leases->take($id);
        $before($reviewer);
        $reviewer->recordAgentSession('session-1', self::ACCOUNT);
        $this->fixture->entities->flush();
        $leases->recordInterrupted($reviewer);

        return $id;
    }
}
