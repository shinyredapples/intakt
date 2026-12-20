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
use Intakt\Core\Lanes\Infrastructure\UnchangedColumn;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\RequestCiAfterBlockerMerge;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LogLevel;

#[CoversClass(RequestCiAfterBlockerMerge::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[CoversClass(UnchangedColumn::class)]
#[UsesClass(StartingEntry::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ChangeId::class)]
final class RequestCiAfterBlockerMergeTest extends KernelTestCase
{
    private const string HEAD = '4872dddddddddddddddddddddddddddddddddddd';
    private const string NEWER_HEAD = '4872eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const string PULL_4871 = 'https://github.com/acme/widget/pull/4871';
    private const string PULL_4872 = 'https://github.com/acme/widget/pull/4872';

    private HoldLog $log;

    public function testAHeadWhoseBlockerMergedGetsOneCiRequestAndJudgesOnlyLaterRuns(): void
    {
        $held = $this->held();
        $forge = $this->blockerIn(BranchChangeState::Merged);
        $forge->expects($this->once())->method('nudge')->with('widget', new ChangeId(self::PULL_4872));

        self::assertTrue($this->request($forge)($held, $this->lookAt($held), $this->redCi()));

        $stored = $this->stored();
        self::assertNull($stored->heldBy);
        self::assertEquals(new DateTimeImmutable('2026-12-11T09:00:00Z'), $stored->freshCiAfter);
        self::assertNull($stored->ciToJudge($this->redCi())->decidingState(), 'The red run the request replaced no longer counts.');
    }

    public function testTheRequestStartsTheHeadsWaitForCiAgain(): void
    {
        $held = $this->held();
        $look = $this->lookAt($held);
        $this->heads()->recordPending($held, new DateTimeImmutable('2026-12-11T08:00:00Z'), $look);
        $this->heads()->recordNoRuns($held, new DateTimeImmutable('2026-12-11T08:00:00Z'));
        $forge = $this->blockerIn(BranchChangeState::Merged);
        $forge->expects($this->once())->method('nudge');

        self::assertTrue($this->request($forge)($this->stored(), $look, $this->redCi()));

        self::assertNull($this->stored()->pendingSince);
        self::assertNull($this->stored()->noRunsSince);
    }

    public function testABlockerClosedWithoutMergingRequestsNothingAndTheHeadGoesBack(): void
    {
        $held = $this->held();
        $forge = $this->blockerIn(BranchChangeState::ClosedUnmerged);
        $forge->expects($this->never())->method('nudge');

        self::assertFalse($this->request($forge)($held, $this->lookAt($held), $this->redCi()));
        self::assertSame(self::PULL_4871, $this->stored()->heldBy);
    }

    public function testAHeadThatNowFailsMoreThanTheAuditRequestsNothingAndGoesBack(): void
    {
        $held = $this->held();
        $forge = $this->blockerIn(BranchChangeState::Merged);
        $forge->expects($this->never())->method('nudge');

        self::assertFalse($this->request($forge, gate: null)($held, $this->lookAt($held), $this->redCi()));
    }

    public function testAHeadNoBlockerHeldReadsNothingAndGoesBack(): void
    {
        $this->heads()->queue($this->pushed(self::HEAD), new DateTimeImmutable('2026-12-11T09:10:00Z'));
        $red = $this->stored();
        $forge = $this->createMock(CiStartNudges::class);
        $forge->expects($this->never())->method('stateOf');

        self::assertFalse($this->request($forge)($red, $this->lookAt($red), $this->redCi()));
    }

    public function testAHeldHeadThatMovedOnRequestsNothingAndWaitsForItsReplacement(): void
    {
        $held = $this->held();
        $forge = $this->blockerIn(BranchChangeState::Merged);
        $forge->expects($this->never())->method('nudge');

        self::assertTrue($this->request($forge, stillTheHead: false)($held, $this->lookAt($held), $this->redCi()));
        self::assertSame(self::PULL_4871, $this->stored()->heldBy);
    }

    public function testARefusedRequestIsNotRecordedAsAcceptedAndTheHeadGoesBack(): void
    {
        $held = $this->held();
        $forge = $this->blockerIn(BranchChangeState::Merged);
        $forge->expects($this->once())->method('nudge')->willThrowException(new ForgeWriteFailed('GitHub answered 403 to a write.'));
        $look = $this->lookAt($held);

        self::assertFalse($this->request($forge)($held, $look, $this->redCi()));

        self::assertSame(self::PULL_4871, $this->stored()->heldBy);
        self::assertNull($this->stored()->freshCiAfter);
        self::assertTrue($this->heads()->sendBack($held, $look), 'The look that was refused still sends the head back.');
        self::assertSame([LogLevel::WARNING], $this->log->levels);
    }

    public function testAnUnreadableBlockerStateSendsTheHeadBackAsUsual(): void
    {
        $held = $this->held();
        $forge = $this->createMock(CiStartNudges::class);
        $forge->method('stateOf')->willThrowException(new ForgeReadFailed('GitHub answered the read of pull request #4871 without a known state.'));
        $forge->expects($this->never())->method('nudge');

        self::assertFalse($this->request($forge)($held, $this->lookAt($held), $this->redCi()));
        self::assertSame([LogLevel::WARNING], $this->log->levels);
    }

    // Both looks read the held entry and the older one asks only after the newer one started, forced in this order because a race decided by timing would prove nothing.
    public function testOfTwoLooksThatReadTheSameHoldOnlyTheNewerRequestsCi(): void
    {
        $held = $this->held();
        $older = $this->lookAt($held);
        $newer = $this->lookAt($held);
        $forge = $this->blockerIn(BranchChangeState::Merged);
        $forge->expects($this->once())->method('nudge');

        self::assertTrue($this->request($forge)($held, $newer, $this->redCi()));
        self::assertTrue($this->request($forge)($held, $older, $this->redCi()), 'The older look leaves the entry to the newer one.');
        self::assertFalse($this->heads()->sendBack($held, $newer), 'A look that read the entry before the request sends nothing back after it.');
    }

    // A push replaces the entry between the look's read and its claim, forced in this order because a race decided by timing would prove nothing.
    public function testAReplacementBeforeTheClaimGetsNoRequestAndInheritsNoHold(): void
    {
        $held = $this->held();
        $look = $this->lookAt($held);
        $this->heads()->queue($this->pushed(self::NEWER_HEAD), new DateTimeImmutable('2026-12-11T09:20:00Z'));
        $forge = $this->blockerIn(BranchChangeState::Merged);
        $forge->expects($this->never())->method('nudge');

        self::assertTrue($this->request($forge)($held, $look, $this->redCi()));

        $replacement = $this->stored();
        self::assertSame(self::NEWER_HEAD, $replacement->head);
        self::assertNull($replacement->heldBy);
        self::assertNull($replacement->freshCiAfter);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->log = new HoldLog();
    }

    private function held(): ReviewLaneHead
    {
        $this->heads()->queue($this->pushed(self::HEAD), new DateTimeImmutable('2026-12-11T09:10:00Z'));
        $queued = $this->stored();
        $this->heads()->recordHold($queued, $this->lookAt($queued), new ChangeId(self::PULL_4871));

        return $this->stored();
    }

    private function blockerIn(BranchChangeState $state): CiStartNudges&MockObject
    {
        $forge = $this->createMock(CiStartNudges::class);
        $forge->method('stateOf')->willReturnCallback(static fn (string $project, ChangeId $change): BranchChangeState => self::PULL_4871 === $change->value ? $state : throw new LogicException('Only the blocker that held the head is read.'));

        return $forge;
    }

    private function request(CiStartNudges $forge, ?string $gate = 'audit', bool $stillTheHead = true): RequestCiAfterBlockerMerge
    {
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('soleFailedGateOf')->willReturn($gate);
        $changes = self::createStub(ChangeHeads::class);
        $changes->method('isHeadOf')->willReturn($stillTheHead);

        return new RequestCiAfterBlockerMerge($forge, $evidence, $changes, $this->heads(), $this->log);
    }

    private function lookAt(ReviewLaneHead $red): int
    {
        return $this->heads()->startLook($red) ?? throw new LogicException('The red head was not queued.');
    }

    private function redCi(): CiState
    {
        return new CiState(new CommitId(self::HEAD), [new CiRun(new CiRunOrigin('10', 'pull_request', null), CiRunState::Failed, new DateTimeImmutable('2026-12-11T09:00:00Z'))]);
    }

    private function stored(): ReviewLaneHead
    {
        return $this->heads()->queued('widget', new ChangeId(self::PULL_4872)) ?? throw new LogicException('The red head was not queued.');
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function pushed(string $head): PushedHead
    {
        return new PushedHead('widget', new ChangeId(self::PULL_4872), new CommitId($head));
    }

    private function manager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
