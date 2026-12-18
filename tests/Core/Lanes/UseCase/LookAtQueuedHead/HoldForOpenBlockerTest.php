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
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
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
    private const string OTHER_HEAD = '4872eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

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

    public function testTheFirstHoldOfAHeadLogsAtInfoAndLaterLooksAtDebug(): void
    {
        $logger = new HoldLog();
        $hold = new HoldForOpenBlocker($this->blockerOpen(), $this->soleFailure('audit'), $logger);

        self::assertTrue($hold($this->red(), $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->red(), $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->red(self::OTHER_HEAD), $this->ci(CiRunState::Failed)));

        self::assertSame([LogLevel::INFO, LogLevel::DEBUG, LogLevel::INFO], $logger->levels);
    }

    public function testAtTheLimitOnlyTheHeadLookedAtLongestAgoIsForgotten(): void
    {
        $logger = new HoldLog();
        $hold = new HoldForOpenBlocker($this->blockerOpen(), $this->soleFailure('audit'), $logger);
        $heads = array_map(static fn (int $n): string => sprintf('%040x', $n), range(1, 1000));
        foreach ($heads as $head) {
            self::assertTrue($hold($this->red($head), $this->ci(CiRunState::Failed)));
        }
        self::assertTrue($hold($this->red($heads[0]), $this->ci(CiRunState::Failed)));
        $logger->levels = [];

        self::assertTrue($hold($this->red(self::HEAD), $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->red($heads[0]), $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->red($heads[2]), $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->red($heads[1]), $this->ci(CiRunState::Failed)));

        self::assertSame([LogLevel::INFO, LogLevel::DEBUG, LogLevel::DEBUG, LogLevel::INFO], $logger->levels);
    }

    public function testARateLimitedReadOfTheBlockerMarksSendsTheHeadBackAsUsual(): void
    {
        $marks = self::createStub(BlockerMarks::class);
        $marks->method('hasOpenBlockerBesides')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-11T10:00:00Z')));

        self::assertFalse(new HoldForOpenBlocker($marks, $this->soleFailure('audit'), new NullLogger())($this->red(), $this->ci(CiRunState::Failed)));
    }

    public function testARateLimitedReadOfTheGateEvidenceSendsTheHeadBackAsUsual(): void
    {
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('soleFailedGateOf')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-11T10:00:00Z')));
        $logger = new HoldLog();

        self::assertFalse(new HoldForOpenBlocker($this->blockerOpen(), $evidence, $logger)($this->red(), $this->ci(CiRunState::Failed)));
        self::assertSame([LogLevel::WARNING], $logger->levels);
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

    private function red(string $head = self::HEAD): ReviewLaneHead
    {
        $at = new DateTimeImmutable('2026-12-11T09:10:00Z');

        return new ReviewLaneHead(Uuid::v7(), 'widget', 'https://github.com/acme/widget/pull/4872', $head, $at, null, null, 1, 1, null, null, null, null, 1, false);
    }

    private function ci(CiRunState $state): CiState
    {
        return new CiState(new CommitId(self::HEAD), [new CiRun(new CiRunOrigin('10', 'pull_request', null), $state, new DateTimeImmutable('2026-12-11T09:00:00Z'))]);
    }
}
