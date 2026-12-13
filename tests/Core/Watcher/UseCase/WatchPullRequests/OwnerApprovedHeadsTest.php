<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\AwaitedOwnerApproval;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(OwnerApprovedHeads::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(AwaitedOwnerApproval::class)]
final class OwnerApprovedHeadsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/8';
    private const string HEAD = '2222222222222222222222222222222222222222';
    private const string ROUND = '0198c1a0-0000-7000-8000-000000000001';

    private InMemoryLedger $ledger;

    private LockFactory $locks;

    public function testTheOwnersApprovalOfTheHeadTheFindingsWaitOnIsRecordedForThatHeadAndRound(): void
    {
        $this->recordFor(self::HEAD, $this->approvals(true));

        self::assertSame(['{"project":"alpha","change":"'.addcslashes(self::PULL, '/').'","head":"'.self::HEAD.'","round":"'.self::ROUND.'"}'], $this->ownerLines());
    }

    public function testTheForgeIsAskedForTheApprovalOfTheRoundTheFindingsWaitOn(): void
    {
        $approvals = $this->createMock(OwnerApprovals::class);
        $approvals->expects(self::once())->method('approvesHead')->with('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD), new ReviewToken(self::ROUND))->willReturn(false);

        $this->recordFor(self::HEAD, $approvals);
    }

    public function testNoApprovalOfTheHeadRecordsNothing(): void
    {
        $this->recordFor(self::HEAD, $this->approvals(false));

        self::assertSame([], $this->ownerLines());
    }

    public function testAHeadAwaitingTheOwnerThatIsNotTheListedHeadAsksTheForgeNothing(): void
    {
        $approvals = $this->createMock(OwnerApprovals::class);
        $approvals->expects(self::never())->method('approvesHead');

        $this->recordFor(str_repeat('a', 40), $approvals);

        self::assertSame([], $this->ownerLines());
    }

    public function testAChangeThatWaitsOnNoOwnerFindingsAsksTheForgeNothing(): void
    {
        $approvals = $this->createMock(OwnerApprovals::class);
        $approvals->expects(self::never())->method('approvesHead');

        $this->recordFor(null, $approvals);

        self::assertSame([], $this->ownerLines());
    }

    public function testAForgeWithoutOwnerApprovalsRecordsNothing(): void
    {
        $this->recordFor(self::HEAD, null);

        self::assertSame([], $this->ownerLines());
    }

    // Forced order: a second pass reads and records the same approval while the first pass is still reading it, so the first must find the wait settled under the lock.
    public function testOverlappingPassesThatReadTheSameApprovalRecordItOnce(): void
    {
        $statuses = $this->awaitingUntilRecorded();
        $change = $this->listedChange();
        $other = new OwnerApprovedHeads($statuses, new WatcherLedger($this->ledger), $this->locks, $this->approvals(true));
        $first = self::createStub(OwnerApprovals::class);
        $first->method('approvesHead')->willReturnCallback(static function () use ($other, $change): bool {
            $other->recordFor('alpha', $change);

            return true;
        });

        new OwnerApprovedHeads($statuses, new WatcherLedger($this->ledger), $this->locks, $first)->recordFor('alpha', $change);

        self::assertCount(1, $this->ownerLines());
    }

    public function testAPassThatFindsTheApprovalLockHeldRecordsNothing(): void
    {
        $held = $this->locks->createLock('watcher-owner-approval-'.hash('sha256', json_encode(['alpha', self::PULL], JSON_THROW_ON_ERROR)));
        self::assertTrue($held->acquire(false));

        $this->recordFor(self::HEAD, $this->approvals(true));

        self::assertSame([], $this->ownerLines());
    }

    // A new round of the same head was published while the approval of the earlier one was read, so that approval settles nothing of the new round.
    public function testAnApprovalReadForARoundAnotherRoundReplacedMeanwhileRecordsNothing(): void
    {
        $waits = [$this->awaited(self::ROUND), $this->awaited('0198c1a0-0000-7000-8000-000000000002')];
        $statuses = self::createStub(LatestRoundStatus::class);
        $statuses->method('ownerApprovalAwaited')->willReturnCallback(static function () use (&$waits): AwaitedOwnerApproval {
            return count($waits) > 1 ? array_shift($waits) : $waits[0];
        });

        new OwnerApprovedHeads($statuses, new WatcherLedger($this->ledger), $this->locks, $this->approvals(true))->recordFor('alpha', $this->listedChange());

        self::assertSame([], $this->ownerLines());
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
        $this->locks = new LockFactory(new InMemoryStore());
    }

    private function approvals(bool $approved): OwnerApprovals
    {
        $approvals = self::createStub(OwnerApprovals::class);
        $approvals->method('approvesHead')->willReturn($approved);

        return $approvals;
    }

    // Read from the ledger, as the stored status reads it, so the wait ends once an approval line is there.
    private function awaitingUntilRecorded(): LatestRoundStatus
    {
        $ledger = $this->ledger;
        $statuses = self::createStub(LatestRoundStatus::class);
        $statuses->method('ownerApprovalAwaited')->willReturnCallback(fn (): ?AwaitedOwnerApproval => $ledger->newestOfKind(LedgerEventKind::OwnerApprovedHead) instanceof RecordedEvent ? null : $this->awaited(self::ROUND));

        return $statuses;
    }

    private function awaited(string $round, string $head = self::HEAD): AwaitedOwnerApproval
    {
        return new AwaitedOwnerApproval(new CommitId($head), new ReviewToken($round));
    }

    private function listedChange(): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId(self::HEAD), new DateTimeImmutable('2026-12-13 10:00:00'));
    }

    private function recordFor(?string $awaiting, ?OwnerApprovals $approvals): void
    {
        $statuses = self::createStub(LatestRoundStatus::class);
        $statuses->method('ownerApprovalAwaited')->willReturn(null === $awaiting ? null : $this->awaited(self::ROUND, $awaiting));

        new OwnerApprovedHeads($statuses, new WatcherLedger($this->ledger), $this->locks, $approvals)->recordFor('alpha', $this->listedChange());
    }

    /**
     * @return list<string>
     */
    private function ownerLines(): array
    {
        return array_map(static fn (RecordedEvent $line): string => $line->event->payload, iterator_to_array($this->ledger->readOfKindsMentioning(new Mentions('alpha'), LedgerEventKind::OwnerApprovedHead), false));
    }
}
