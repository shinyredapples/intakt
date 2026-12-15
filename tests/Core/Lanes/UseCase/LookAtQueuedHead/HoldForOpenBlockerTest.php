<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\HoldForOpenBlocker;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

#[CoversClass(HoldForOpenBlocker::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(CommitId::class)]
final class HoldForOpenBlockerTest extends TestCase
{
    private const string HEAD = '4872dddddddddddddddddddddddddddddddddddd';

    public function testAHeadFailingOnlyTheAuditWhileABlockerIsOpenIsHeld(): void
    {
        self::assertTrue(new HoldForOpenBlocker($this->blockerOpen(), $this->soleFailure('audit'), new NullLogger())($this->red(), $this->ci(CiRunState::Failed)));
    }

    public function testACancelledHeadIsNotHeldAndNothingIsRead(): void
    {
        $marks = $this->createMock(BlockerMarks::class);
        $marks->expects($this->never())->method('hasOpenBlockerBesides');

        self::assertFalse(new HoldForOpenBlocker($marks, $this->soleFailure('audit'), new NullLogger())($this->red(), $this->ci(CiRunState::Cancelled)));
    }

    public function testAHeadFailingOnlyAnotherGateWhileABlockerIsOpenIsNotHeld(): void
    {
        self::assertFalse(new HoldForOpenBlocker($this->blockerOpen(), $this->soleFailure('tests'), new NullLogger())($this->red(), $this->ci(CiRunState::Failed)));
    }

    private function blockerOpen(): BlockerMarks
    {
        $marks = self::createStub(BlockerMarks::class);
        $marks->method('hasOpenBlockerBesides')->willReturn(true);

        return $marks;
    }

    private function soleFailure(string $gate): CiGateEvidence
    {
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('soleFailedGateOf')->willReturn($gate);

        return $evidence;
    }

    private function red(): ReviewLaneHead
    {
        $at = new DateTimeImmutable('2026-12-11T09:10:00Z');

        return new ReviewLaneHead(Uuid::v7(), 'widget', 'https://github.com/acme/widget/pull/4872', self::HEAD, $at, null, null, 1, 1, null, null, null, null, 1, false);
    }

    private function ci(CiRunState $state): CiState
    {
        return new CiState(new CommitId(self::HEAD), [new CiRun(new CiRunOrigin('10', 'pull_request', null), $state, new DateTimeImmutable('2026-12-11T09:00:00Z'))]);
    }
}
