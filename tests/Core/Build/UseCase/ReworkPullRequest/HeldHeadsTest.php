<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\UseCase\ReworkPullRequest\HeldHeads;
use Intakt\Core\Build\UseCase\ReworkPullRequest\HoldNotRecorded;
use Intakt\Core\Build\UseCase\ReworkPullRequest\MainHead;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkDecision;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRequest;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRuns;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(HeldHeads::class)]
#[CoversClass(MainHead::class)]
#[CoversClass(HoldNotRecorded::class)]
#[UsesClass(ReworkRequest::class)]
#[UsesClass(ReworkDecision::class)]
#[UsesClass(ReworkRuns::class)]
#[UsesClass(PullRequestHead::class)]
#[Group('persistence')]
final class HeldHeadsTest extends KernelTestCase
{
    private const string CHANGE = 'https://github.com/acme/widgets/pull/10';
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string NEW_HEAD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string MAIN = 'cccccccccccccccccccccccccccccccccccccccc';
    private const string MOVED = 'dddddddddddddddddddddddddddddddddddddddd';

    private Ledger $ledger;

    private InMemoryStore $locks;

    private ?string $main = self::MAIN;

    public function testAMoveOfMainReleasesAHoldOnceIntoAMergeOfMain(): void
    {
        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);
        $this->main = self::MOVED;

        $this->holds()->releaseWhereMainMoved('acme');
        $this->holds()->releaseWhereMainMoved('acme');

        $release = PayloadFields::of($this->only(LedgerEventKind::ReworkHoldReleased));
        self::assertSame([$this->only(LedgerEventKind::ReworkHeld)->id->toRfc4122(), self::HEAD, self::MOVED, HeldHeads::MERGE_MAIN], [$release->text('hold'), $release->text('head'), $release->text('main'), $release->text('route')]);
        self::assertSame(ReworkRuns::subjectOfAddress(self::CHANGE), $this->only(LedgerEventKind::ReworkHoldReleased)->event->subject);
    }

    public function testAnUnmovedMainReleasesNothing(): void
    {
        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::RedCi);

        $this->holds()->releaseWhereMainMoved('acme');

        self::assertSame([], [...$this->ledger->readOfKind(LedgerEventKind::ReworkHoldReleased)]);
        self::assertTrue($this->holds()->isHeld('acme', $this->open(self::HEAD)));
    }

    public function testAHoldIsOfItsOwnHeadOnlySoANewHeadIsNotHeld(): void
    {
        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);

        self::assertTrue($this->holds()->isHeld('acme', $this->open(self::HEAD)));
        self::assertFalse($this->holds()->isHeld('acme', $this->open(self::NEW_HEAD)));
        self::assertFalse($this->holds()->isHeld('other', $this->open(self::HEAD)));
    }

    public function testAReleasedHoldNoLongerHoldsAndOffersItsReleaseToOneRun(): void
    {
        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);
        $this->main = self::MOVED;
        $this->holds()->releaseWhereMainMoved('acme');

        self::assertFalse($this->holds()->isHeld('acme', $this->open(self::HEAD)));
        self::assertSame($this->only(LedgerEventKind::ReworkHoldReleased)->id->toRfc4122(), $this->holds()->unspentReleaseOf('acme', $this->open(self::HEAD)));
    }

    public function testARunThatSpentTheReleaseLeavesNoMergeOfMainForTheNextRunOfTheUnchangedHead(): void
    {
        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);
        $this->main = self::MOVED;
        $this->holds()->releaseWhereMainMoved('acme');
        $release = $this->holds()->unspentReleaseOf('acme', $this->open(self::HEAD));

        new ReworkRuns($this->ledger)->recordAccepted($this->request(), $this->open(self::HEAD), ReworkDecision::accepted(2, $this->open(self::HEAD), [])->spending($release));

        self::assertNull($this->holds()->unspentReleaseOf('acme', $this->open(self::HEAD)));
        self::assertFalse($this->holds()->isHeld('acme', $this->open(self::HEAD)));
    }

    public function testAHeadHeldAgainAfterItsReleaseOffersNoRelease(): void
    {
        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);
        $this->main = self::MOVED;
        $this->holds()->releaseWhereMainMoved('acme');

        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);

        self::assertTrue($this->holds()->isHeld('acme', $this->open(self::HEAD)));
        self::assertNull($this->holds()->unspentReleaseOf('acme', $this->open(self::HEAD)));
    }

    public function testABusyLockLeavesTheHoldToTheNextTick(): void
    {
        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);
        $this->main = self::MOVED;
        $decision = new LockFactory($this->locks)->createLock(ReworkRuns::subjectOfAddress(self::CHANGE));
        self::assertTrue($decision->acquire(false));

        $this->holds()->releaseWhereMainMoved('acme');
        $whileBusy = [...$this->ledger->readOfKind(LedgerEventKind::ReworkHoldReleased)];
        $decision->release();
        $this->holds()->releaseWhereMainMoved('acme');

        self::assertSame([], $whileBusy);
        self::assertCount(1, [...$this->ledger->readOfKind(LedgerEventKind::ReworkHoldReleased)]);
    }

    public function testAHoldIsNotRecordedWithoutTheLockTheDecisionTakes(): void
    {
        $locks = self::createStub(LockFactory::class);
        $lock = self::createStub(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $locks->method('createLock')->willReturn($lock);
        $holds = new HeldHeads($this->ledger, $this->mainHead(), $locks, new NullLogger());

        try {
            $holds->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);
            self::fail('The hold was recorded without the lock.');
        } catch (HoldNotRecorded) {
            self::assertSame([], [...$this->ledger->readOfKind(LedgerEventKind::ReworkHeld)]);
        }
    }

    public function testAnUnreadableMainLeavesTheHoldStanding(): void
    {
        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);
        $this->main = null;

        $this->holds()->releaseWhereMainMoved('acme');

        self::assertTrue($this->holds()->isHeld('acme', $this->open(self::HEAD)));
    }

    public function testAHoldOfAnotherProjectIsNotReleasedByThisProjectsTick(): void
    {
        $this->holds()->hold(new ReworkRequest('other', 10), $this->head(self::HEAD), HoldReason::OutsideChange);
        $this->main = self::MOVED;

        $this->holds()->releaseWhereMainMoved('acme');

        self::assertSame([], [...$this->ledger->readOfKind(LedgerEventKind::ReworkHoldReleased)]);
    }

    public function testAHoldIsNotRecordedWhenMainCannotBeRead(): void
    {
        $this->main = null;

        $this->expectExceptionObject(HoldNotRecorded::mainUnread('acme'));

        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);
    }

    public function testAHoldTheLedgerRefusesIsNotRecorded(): void
    {
        $this->ledger = new InMemoryLedger(0);

        $this->expectException(HoldNotRecorded::class);

        $this->holds()->hold($this->request(), $this->head(self::HEAD), HoldReason::OutsideChange);
    }

    // The SQLite ledger, because the release reads the holds of a project by kind, which the in-memory ledger does not answer.
    protected function setUp(): void
    {
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $this->ledger = $ledger;
        $this->locks = new InMemoryStore();
    }

    private function holds(): HeldHeads
    {
        return new HeldHeads($this->ledger, $this->mainHead(), new LockFactory($this->locks), new NullLogger());
    }

    private function mainHead(): MainHead
    {
        $branches = self::createStub(ForgeBranches::class);
        $branches->method('branches')->willReturnCallback(fn (): array => null === $this->main ? throw new ForgeReadFailed('The forge is down.') : [new ForgeBranch('main', new CommitId($this->main), true, true, false)]);
        $forge = self::createStub(ProjectForgeBranches::class);
        $forge->method('of')->willReturn($branches);

        return new MainHead([$forge]);
    }

    private function request(): ReworkRequest
    {
        return new ReworkRequest('acme', 10);
    }

    private function head(string $head): PullRequestHead
    {
        return new PullRequestHead(new ChangeId(self::CHANGE), new CommitId($head));
    }

    private function open(string $head): OpenChange
    {
        return new OpenChange(new ChangeId(self::CHANGE), new CommitId($head), new DateTimeImmutable('2026-12-01T10:00:00Z'));
    }

    private function only(LedgerEventKind $kind): RecordedEvent
    {
        $rows = [...$this->ledger->readOfKind($kind)];
        self::assertCount(1, $rows);

        return $rows[0];
    }
}
