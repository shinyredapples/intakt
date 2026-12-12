<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Forge\Contract;

use DateInterval;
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
    public function testAHeadWithoutRunsHasNoDecidingState(): void
    {
        self::assertNull($this->stateOf()->decidingState());
    }

    public function testACancelledRunThatANewerRunOfTheSameOriginReplacedDecidesNothing(): void
    {
        self::assertSame(CiRunState::Succeeded, $this->stateOf($this->ciRun(CiRunState::Cancelled, 60), $this->ciRun(CiRunState::Succeeded, 65))->decidingState());
    }

    public function testACancelledRunNothingReplacedDecidesOverARunStillGoing(): void
    {
        self::assertSame(CiRunState::Cancelled, $this->stateOf($this->ciRun(CiRunState::Unfinished, 55), $this->ciRun(CiRunState::Cancelled, 60))->decidingState());
    }

    public function testAFailedRunDecidesOverACancelledOne(): void
    {
        self::assertSame(CiRunState::Failed, $this->stateOf($this->ciRun(CiRunState::Cancelled, 60), $this->ciRun(CiRunState::Failed, 60))->decidingState());
    }

    public function testAHeadWithoutRunsHasNotSettled(): void
    {
        self::assertFalse($this->stateOf()->hasSettled());
    }

    public function testAQueuedRunANewerRunOfTheSameOriginReplacedDoesNotKeepTheHeadUnsettled(): void
    {
        self::assertTrue($this->stateOf($this->ciRun(CiRunState::Queued, 60), $this->ciRun(CiRunState::Succeeded, 65))->hasSettled());
    }

    public function testARunStillGoingOrQueuedAndNotReplacedKeepsTheHeadUnsettled(): void
    {
        self::assertSame([false, false], [
            $this->stateOf($this->ciRun(CiRunState::Failed, 60), $this->ciRun(CiRunState::Unfinished, 55))->hasSettled(),
            $this->stateOf($this->ciRun(CiRunState::Queued, 60))->hasSettled(),
        ]);
    }

    private function stateOf(CiRun ...$runs): CiState
    {
        return new CiState(new CommitId(str_repeat('a', 40)), array_values($runs));
    }

    private function ciRun(CiRunState $state, int $minutesAfterNine): CiRun
    {
        $startedAt = new DateTimeImmutable('2026-11-02T09:00:00+00:00')->add(new DateInterval('PT'.$minutesAfterNine.'M'));

        return new CiRun(new CiRunOrigin('ci', 'pull_request', new ChangeId('7')), $state, $startedAt);
    }
}
