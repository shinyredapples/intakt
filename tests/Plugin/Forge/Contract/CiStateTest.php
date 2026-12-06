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
    public function testCiWhoseRunsAllSucceededHasFinished(): void
    {
        self::assertTrue($this->stateOf($this->ciRun('ci', CiRunState::Succeeded))->hasFinished());
    }

    public function testCiWithAFailedRunHasFinishedWhileAnotherRunStillGoes(): void
    {
        self::assertTrue($this->stateOf($this->ciRun('ci', CiRunState::Failed), $this->ciRun('lint', CiRunState::Unfinished))->hasFinished());
    }

    public function testCiWithARunningRunBesideASucceededOneHasNotFinished(): void
    {
        self::assertFalse($this->stateOf($this->ciRun('ci', CiRunState::Succeeded), $this->ciRun('lint', CiRunState::Unfinished))->hasFinished());
    }

    public function testCiWithNoRunYetHasNotFinished(): void
    {
        self::assertFalse($this->stateOf()->hasFinished());
    }

    public function testCiWhoseOnlyRunWasCancelledHasNotFinished(): void
    {
        self::assertFalse($this->stateOf($this->ciRun('ci', CiRunState::Cancelled))->hasFinished());
    }

    public function testAQueuedRunReplacedByANewerRunOfTheSameOriginNoLongerHoldsTheHead(): void
    {
        $queued = $this->ciRun('ci', CiRunState::Queued);
        $newer = new CiRun($queued->origin, CiRunState::Succeeded, $queued->startedAt->modify('+1 minute'));

        self::assertTrue($this->stateOf($queued, $newer)->hasFinished());
        self::assertSame([$newer], $this->stateOf($queued, $newer)->withoutReplacedRuns()->runs);
    }

    private function ciRun(string $name, CiRunState $state): CiRun
    {
        return new CiRun(new CiRunOrigin($name, 'pull_request', new ChangeId('7')), $state, new DateTimeImmutable('2026-12-06T10:00:00+00:00'));
    }

    private function stateOf(CiRun ...$runs): CiState
    {
        return new CiState(new CommitId(str_repeat('a', 40)), array_values($runs));
    }
}
