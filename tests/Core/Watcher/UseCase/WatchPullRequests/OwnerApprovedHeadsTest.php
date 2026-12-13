<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Ledger\Contract\RecordedEvent;
use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerApprovedHeads::class)]
#[UsesClass(WatcherLedger::class)]
final class OwnerApprovedHeadsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/8';
    private const string HEAD = '2222222222222222222222222222222222222222';

    private InMemoryLedger $ledger;

    public function testTheOwnersApprovalOfTheHeadTheFindingsWaitOnIsRecordedForThatHead(): void
    {
        $this->recordFor(self::HEAD, $this->approvals(true));

        self::assertSame(['{"project":"alpha","change":"'.addcslashes(self::PULL, '/').'","head":"'.self::HEAD.'"}'], $this->ownerLines());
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

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
    }

    private function recordFor(?string $awaiting, ?OwnerApprovals $approvals): void
    {
        $statuses = self::createStub(LatestRoundStatus::class);
        $statuses->method('headAwaitingOwner')->willReturn(null === $awaiting ? null : new CommitId($awaiting));

        new OwnerApprovedHeads($statuses, new WatcherLedger($this->ledger), $approvals)->recordFor('alpha', new OpenChange(new ChangeId(self::PULL), new CommitId(self::HEAD), new DateTimeImmutable('2026-12-13 10:00:00')));
    }

    private function approvals(bool $approved): OwnerApprovals
    {
        $approvals = self::createStub(OwnerApprovals::class);
        $approvals->method('approvesHead')->willReturn($approved);

        return $approvals;
    }

    /**
     * @return list<string>
     */
    private function ownerLines(): array
    {
        $line = $this->ledger->newestOfKind(LedgerEventKind::OwnerApprovedHead);

        return $line instanceof RecordedEvent ? [$line->event->payload] : [];
    }
}
