<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\StartingEntry;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\HoldForOpenBlocker;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MergeMainAfterBlocker;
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
#[UsesClass(MergeMainAfterBlocker::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(StartingEntry::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ChangeId::class)]
final class HoldForOpenBlockerTest extends KernelTestCase
{
    private const string HEAD = '4872dddddddddddddddddddddddddddddddddddd';
    private const string OTHER_HEAD = '4872eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const string PULL_4871 = 'https://github.com/acme/widget/pull/4871';
    private const string PULL_4872 = 'https://github.com/acme/widget/pull/4872';

    public function testAHeadFailingOnlyTheAuditWhileABlockerIsOpenIsHeldAndNamesTheBlocker(): void
    {
        $red = $this->red();

        self::assertTrue($this->hold($this->blockerOpen(), $this->soleFailure('audit'))($red, $this->lookAt($red), $this->ci(CiRunState::Failed)));
        self::assertSame(self::PULL_4871, $this->stored()->heldBy);
    }

    public function testAHoldFromALookANewerLookFollowedNamesNoBlocker(): void
    {
        $red = $this->red();
        $older = $this->lookAt($red);
        $this->lookAt($red);

        self::assertTrue($this->hold($this->blockerOpen(), $this->soleFailure('audit'))($red, $older, $this->ci(CiRunState::Failed)));
        self::assertNull($this->stored()->heldBy);
    }

    public function testACancelledHeadIsNotHeldAndNothingIsRead(): void
    {
        $marks = $this->createMock(BlockerMarks::class);
        $marks->expects($this->never())->method('openBlockerBesides');
        $red = $this->red();

        self::assertFalse($this->hold($marks, $this->soleFailure('audit'))($red, $this->lookAt($red), $this->ci(CiRunState::Cancelled)));
    }

    public function testAHeadFailingOnlyAnotherGateWhileABlockerIsOpenIsNotHeldAndNamesNoBlocker(): void
    {
        $red = $this->red();

        self::assertFalse($this->hold($this->blockerOpen(), $this->soleFailure('tests'))($red, $this->lookAt($red), $this->ci(CiRunState::Failed)));
        self::assertNull($this->stored()->heldBy);
    }

    public function testAHeldHeadThatFailsAnotherGateOnceNoBlockerIsOpenGoesBackWithoutAskingWhetherItMerged(): void
    {
        $red = $this->red();
        $this->heads()->recordHold($red, $this->lookAt($red), new ChangeId(self::PULL_4871));
        $marks = $this->createMock(BlockerMarks::class);
        $marks->expects($this->never())->method('mergeCommitOf');

        self::assertFalse($this->hold($marks, $this->soleFailure('tests'))($this->stored(), $this->lookAt($red), $this->ci(CiRunState::Failed)));
    }

    public function testARedHeadNoBlockerEverHeldGoesBackWithoutAskingWhetherOneMerged(): void
    {
        $red = $this->red();

        self::assertFalse($this->hold($this->noBlockerOpen(), $this->soleFailure('audit'))($red, $this->lookAt($red), $this->ci(CiRunState::Failed)));
    }

    public function testTheFirstHoldOfAHeadLogsAtInfoAndLaterLooksAtDebug(): void
    {
        $logger = new HoldLog();
        $hold = $this->hold($this->blockerOpen(), $this->soleFailure('audit'), $logger);
        $red = $this->red();

        self::assertTrue($hold($red, $this->lookAt($red), $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($red, $this->lookAt($red), $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->unstored(self::OTHER_HEAD), 1, $this->ci(CiRunState::Failed)));

        self::assertSame([LogLevel::INFO, LogLevel::DEBUG, LogLevel::INFO], $logger->levels);
    }

    public function testAtTheLimitOnlyTheHeadLookedAtLongestAgoIsForgotten(): void
    {
        $logger = new HoldLog();
        $hold = $this->hold($this->blockerOpen(), $this->soleFailure('audit'), $logger);
        $heads = array_map(static fn (int $n): string => sprintf('%040x', $n), range(1, 1000));
        foreach ($heads as $head) {
            self::assertTrue($hold($this->unstored($head), 1, $this->ci(CiRunState::Failed)));
        }
        self::assertTrue($hold($this->unstored($heads[0]), 1, $this->ci(CiRunState::Failed)));
        $logger->levels = [];

        self::assertTrue($hold($this->unstored(self::HEAD), 1, $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->unstored($heads[0]), 1, $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->unstored($heads[2]), 1, $this->ci(CiRunState::Failed)));
        self::assertTrue($hold($this->unstored($heads[1]), 1, $this->ci(CiRunState::Failed)));

        self::assertSame([LogLevel::INFO, LogLevel::DEBUG, LogLevel::DEBUG, LogLevel::INFO], $logger->levels);
    }

    public function testARateLimitedReadOfTheBlockerMarksSendsTheHeadBackAsUsual(): void
    {
        $marks = self::createStub(BlockerMarks::class);
        $marks->method('openBlockerBesides')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-11T10:00:00Z')));
        $red = $this->red();

        self::assertFalse($this->hold($marks, $this->soleFailure('audit'))($red, $this->lookAt($red), $this->ci(CiRunState::Failed)));
    }

    public function testARateLimitedReadOfTheGateEvidenceSendsTheHeadBackAsUsual(): void
    {
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('soleFailedGateOf')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-11T10:00:00Z')));
        $logger = new HoldLog();
        $red = $this->red();

        self::assertFalse($this->hold($this->blockerOpen(), $evidence, $logger)($red, $this->lookAt($red), $this->ci(CiRunState::Failed)));
        self::assertSame([LogLevel::WARNING], $logger->levels);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    private function red(string $head = self::HEAD): ReviewLaneHead
    {
        $this->heads()->queue(new PushedHead('widget', new ChangeId(self::PULL_4872), new CommitId($head)), new DateTimeImmutable('2026-12-11T09:10:00Z'));

        return $this->stored();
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

    private function hold(BlockerMarks $marks, CiGateEvidence $evidence, LoggerInterface $logger = new NullLogger()): HoldForOpenBlocker
    {
        return new HoldForOpenBlocker($marks, $evidence, $logger, $this->heads(), NoBlockerDetection::afterMerge($this->heads(), $marks));
    }

    private function lookAt(ReviewLaneHead $red): int
    {
        return $this->heads()->startLook($red) ?? throw new LogicException('The red head was not queued.');
    }

    private function ci(CiRunState $state): CiState
    {
        return new CiState(new CommitId(self::HEAD), [new CiRun(new CiRunOrigin('10', 'pull_request', null), $state, new DateTimeImmutable('2026-12-11T09:00:00Z'))]);
    }

    private function stored(): ReviewLaneHead
    {
        return $this->heads()->queued('widget', new ChangeId(self::PULL_4872)) ?? throw new LogicException('The red head was not queued.');
    }

    private function noBlockerOpen(): BlockerMarks
    {
        $marks = self::createStub(BlockerMarks::class);
        $marks->method('openBlockerBesides')->willReturn(null);

        return $marks;
    }

    // Only for the log's memory, whose heads need no row, because a hold of an entry that is gone writes nothing.
    private function unstored(string $head): ReviewLaneHead
    {
        return new ReviewLaneHead(Uuid::v7(), 'widget', self::PULL_4872, $head, new DateTimeImmutable('2026-12-11T09:10:00Z'), null, null, 1, 1);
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
