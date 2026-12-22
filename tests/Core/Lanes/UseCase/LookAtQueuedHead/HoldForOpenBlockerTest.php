<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\HoldForOpenBlocker;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

#[CoversClass(HoldForOpenBlocker::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(CommitId::class)]
final class HoldForOpenBlockerTest extends KernelTestCase
{
    private const string HEAD = '4872dddddddddddddddddddddddddddddddddddd';
    private const string OTHER_HEAD = '4872eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const string PULL_4871 = 'https://github.com/acme/widget/pull/4871';

    public function testAHeadFailingOnlyTheAuditWhileABlockerIsOpenIsHeldAndNamesTheBlocker(): void
    {
        $hold = $this->hold($this->blockerOpen(), $this->soleFailure('audit'));
        $red = $this->queued();

        self::assertTrue($hold($red, $this->ci(CiRunState::Failed), $this->lookAt($red)));
        self::assertSame(self::PULL_4871, $this->queued()->heldBy);
    }

    public function testAHoldFromALookANewerLookFollowedNamesNoBlocker(): void
    {
        $red = $this->queued();
        $older = $this->lookAt($red);
        $this->lookAt($red);

        self::assertTrue($this->hold($this->blockerOpen(), $this->soleFailure('audit'))($red, $this->ci(CiRunState::Failed), $older));
        self::assertNull($this->queued()->heldBy);
    }

    public function testACancelledHeadIsNotHeldAndNothingIsRead(): void
    {
        $marks = $this->createMock(BlockerMarks::class);
        $marks->expects($this->never())->method('openBlockerBesides');

        self::assertFalse($this->hold($marks, $this->soleFailure('audit'))($this->red(), $this->ci(CiRunState::Cancelled)));
    }

    public function testAHeadFailingOnlyAnotherGateWhileABlockerIsOpenIsNotHeldAndNamesNoBlocker(): void
    {
        $red = $this->queued();

        self::assertFalse($this->hold($this->blockerOpen(), $this->soleFailure('tests'))($red, $this->ci(CiRunState::Failed), $this->lookAt($red)));
        self::assertNull($this->queued()->heldBy);
    }

    public function testAHeldHeadThatFailsAnotherGateOnceNoBlockerIsOpenGoesBackWithoutAskingWhetherItMerged(): void
    {
        $red = $this->queued();
        $this->heads()->recordHold($red, $this->lookAt($red), new ChangeId(self::PULL_4871));
        $marks = $this->createMock(BlockerMarks::class);
        $marks->expects($this->never())->method('mergeCommitOf');

        self::assertFalse($this->hold($marks, $this->soleFailure('tests'))($this->queued(), $this->ci(CiRunState::Failed)));
    }

    public function testARedHeadNoBlockerEverHeldGoesBackWithoutAskingWhetherOneMerged(): void
    {
        $marks = $this->createMock(BlockerMarks::class);
        $marks->expects($this->never())->method('mergeCommitOf');

        self::assertFalse($this->hold($marks, $this->soleFailure('audit'))($this->red(), $this->ci(CiRunState::Failed)));
    }

    public function testTheFirstHoldOfAHeadLogsAtInfoAndLaterLooksAtDebug(): void
    {
        $logger = new HoldLog();
        $hold = $this->hold($this->blockerOpen(), $this->soleFailure('audit'), $logger);

        self::assertTrue($hold($this->red(), $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->red(), $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->red(self::OTHER_HEAD), $this->ci(CiRunState::Failed)));

        self::assertSame([LogLevel::INFO, LogLevel::DEBUG, LogLevel::INFO], $logger->levels);
    }

    public function testAtTheLimitOnlyTheHeadLookedAtLongestAgoIsForgotten(): void
    {
        $logger = new HoldLog();
        $hold = $this->hold($this->blockerOpen(), $this->soleFailure('audit'), $logger);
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
        $marks->method('openBlockerBesides')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-11T10:00:00Z')));

        self::assertFalse($this->hold($marks, $this->soleFailure('audit'))($this->red(), $this->ci(CiRunState::Failed)));
    }

    public function testARateLimitedReadOfTheGateEvidenceSendsTheHeadBackAsUsual(): void
    {
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('soleFailedGateOf')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-11T10:00:00Z')));
        $logger = new HoldLog();

        self::assertFalse($this->hold($this->blockerOpen(), $evidence, $logger)($this->red(), $this->ci(CiRunState::Failed)));
        self::assertSame([LogLevel::WARNING], $logger->levels);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    private function blockerOpen(): BlockerMarks
    {
        $marks = self::createStub(BlockerMarks::class);
        $marks->method('openBlockerBesides')->willReturn(new ChangeId(self::PULL_4871));

        return $marks;
    }

    private function soleFailure(string $gate): CiGateEvidence
    {
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('soleFailedGateOf')->willReturn($gate);

        return $evidence;
    }

    /**
     * @return Closure(ReviewLaneHead, CiState, int=): bool
     */
    private function hold(BlockerMarks $marks, CiGateEvidence $evidence, LoggerInterface $logger = new NullLogger()): Closure
    {
        $hold = new HoldForOpenBlocker($marks, $evidence, $logger, $this->heads(), NoBlockerDetection::afterMerge($this->heads(), $marks));

        return static fn (ReviewLaneHead $red, CiState $ci, int $look = 1): bool => $hold($red, $look, $ci);
    }

    // The stored entry of #4872, queued by the first call only, because queueing a commit the lane already holds changes nothing.
    private function queued(): ReviewLaneHead
    {
        $change = new ChangeId('https://github.com/acme/widget/pull/4872');
        $this->heads()->queue(new PushedHead('widget', $change, new CommitId(self::HEAD)), new DateTimeImmutable('2026-12-11T09:10:00Z'));

        return $this->heads()->queued('widget', $change) ?? throw new LogicException('The red head was not queued.');
    }

    // Without a row, because a hold of an entry that is gone writes nothing and most tests read only the answer.
    private function red(string $head = self::HEAD): ReviewLaneHead
    {
        $at = new DateTimeImmutable('2026-12-11T09:10:00Z');

        return new ReviewLaneHead(Uuid::v7(), 'widget', 'https://github.com/acme/widget/pull/4872', $head, $at, null, null, 1, 1, null, null, null, null, 1, false);
    }

    private function ci(CiRunState $state): CiState
    {
        return new CiState(new CommitId(self::HEAD), [new CiRun(new CiRunOrigin('10', 'pull_request', null), $state, new DateTimeImmutable('2026-12-11T09:00:00Z'))]);
    }

    private function lookAt(ReviewLaneHead $red): int
    {
        return $this->heads()->startLook($red) ?? throw new LogicException('The red head was not queued.');
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
