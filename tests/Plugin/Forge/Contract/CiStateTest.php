<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Forge\Contract;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CommitId::class)]
final class CiStateTest extends TestCase
{
    public function testAHeadWithoutRunsHasNoDecidingStateAndHasNotSettled(): void
    {
        self::assertSame([null, false], [$this->stateOf()->decidingState(), $this->stateOf()->hasSettled()]);
    }

    public function testAnUnreplacedCancelledRunDecidesOverARunStillGoingButNotOverAFailedOne(): void
    {
        self::assertSame([CiRunState::Cancelled, CiRunState::Failed], [
            $this->stateOf($this->ciRun(CiRunState::Unfinished, 55), $this->ciRun(CiRunState::Cancelled, 60))->decidingState(),
            $this->stateOf($this->ciRun(CiRunState::Cancelled, 60), $this->ciRun(CiRunState::Failed, 60))->decidingState(),
        ]);
    }

    public function testAQueuedRunANewerRunOfTheSameOriginReplacedDoesNotKeepTheHeadUnsettled(): void
    {
        self::assertTrue($this->stateOf($this->ciRun(CiRunState::Queued, 60), $this->ciRun(CiRunState::Succeeded, 65))->hasSettled());
    }

    public function testARunStillGoingOrQueuedAndNotReplacedKeepsTheHeadUnsettled(): void
    {
        self::assertFalse($this->stateOf($this->ciRun(CiRunState::Failed, 60), $this->ciRun(CiRunState::Unfinished, 55))->hasSettled());
    }

    public function testOnlyRunsStartedAfterTheRequestDecideSoAnOldFailureNoLongerOverridesAFreshPass(): void
    {
        $ci = $this->stateOf($this->ciRun(CiRunState::Failed, 0), $this->ciRun(CiRunState::Succeeded, 31));

        self::assertSame([CiRunState::Failed, CiRunState::Succeeded], [$ci->decidingState(), $ci->startedAfter(new DateTimeImmutable('2026-11-02T09:00:00Z'))->decidingState()]);
    }

    public function testARunStartedInTheSameSecondAsTheRequestBoundaryDoesNotCountAsFresh(): void
    {
        self::assertSame([], $this->stateOf($this->ciRun(CiRunState::Failed, 0))->startedAfter(new DateTimeImmutable('2026-11-02T09:00:00Z'))->runs);
    }

    public function testAFreshFailureStillDecidesAfterTheRequest(): void
    {
        $ci = $this->stateOf($this->ciRun(CiRunState::Failed, 0), $this->ciRun(CiRunState::Succeeded, 31), $this->ciRun(CiRunState::Failed, 32));

        self::assertSame(CiRunState::Failed, $ci->startedAfter(new DateTimeImmutable('2026-11-02T09:00:00Z'))->decidingState());
    }

    public function testTheLatestStartIsTheNewestRunsAndNoneWithoutRuns(): void
    {
        self::assertEquals([new DateTimeImmutable('2026-11-02T09:31:00Z'), null], [$this->stateOf($this->ciRun(CiRunState::Failed, 31), $this->ciRun(CiRunState::Failed, 5))->latestStart(), $this->stateOf()->latestStart()]);
    }

    private function stateOf(CiRun ...$runs): CiState
    {
        return new CiState(new CommitId(str_repeat('a', 40)), array_values($runs));
    }

    private function ciRun(CiRunState $state, int $minutesAfterNine): CiRun
    {
        return new CiRun(new CiRunOrigin('ci', 'pull_request', new ChangeId('7')), $state, new DateTimeImmutable('2026-11-02T09:00:00Z')->modify("+{$minutesAfterNine} minutes"));
    }
}
