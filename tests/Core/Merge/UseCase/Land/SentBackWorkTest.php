<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\Land;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\SentBackWork;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SentBackWork::class)]
#[UsesClass(WatchedHeads::class)]
final class SentBackWorkTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string MERGE = '2222222222222222222222222222222222222222';
    private const string LATER_MERGE = '3333333333333333333333333333333333333333';

    private InMemoryLedger $ledger;

    public function testASendBackOfAHeadStandsOnAMergeOfItsMerge(): void
    {
        $this->merged(self::HEAD, self::MERGE);
        $this->merged(self::MERGE, self::LATER_MERGE);
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::HEAD, '09:10:00');

        self::assertTrue($this->isSentBack(self::LATER_MERGE));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function approvalsOfTheMerge(): iterable
    {
        yield 'before the send-back of the head' => ['09:09:59', true];
        yield 'in its second' => ['09:10:00', true];
        yield 'after it' => ['09:10:01', false];
    }

    #[DataProvider('approvalsOfTheMerge')]
    public function testOnlyALaterApprovalOfTheMergeLiftsTheSendBackOfItsHead(string $approvedAt, bool $stands): void
    {
        $this->merged(self::HEAD, self::MERGE);
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::HEAD, '09:10:00');
        $this->decided(LedgerEventKind::OwnerApprovedHead, self::MERGE, $approvedAt);

        self::assertSame($stands, $this->isSentBack(self::MERGE));
    }

    public function testTheLatestApprovalAboveTheSentBackHeadCounts(): void
    {
        $this->merged(self::HEAD, self::MERGE);
        $this->merged(self::MERGE, self::LATER_MERGE);
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::HEAD, '09:10:00');
        $this->decided(LedgerEventKind::OwnerApprovedHead, self::MERGE, '09:20:00');
        $this->decided(LedgerEventKind::OwnerApprovedHead, self::LATER_MERGE, '09:05:00');

        self::assertFalse($this->isSentBack(self::LATER_MERGE));
    }

    public function testALaterApprovalOfTheHeadLeavesTheSendBackOfItsMergeStanding(): void
    {
        $this->merged(self::HEAD, self::MERGE);
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::MERGE, '09:10:00');
        $this->decided(LedgerEventKind::OwnerApprovedHead, self::HEAD, '09:20:00');

        self::assertTrue($this->isSentBack(self::MERGE));
    }

    public function testASendBackOfTheMergeSaysNothingAboutTheHeadUnderIt(): void
    {
        $this->merged(self::HEAD, self::MERGE);
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::MERGE, '09:10:00');

        self::assertFalse($this->isSentBack(self::HEAD));
    }

    public function testACommitIntaktDidNotMergeIsAHeadOfItsOwn(): void
    {
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::HEAD, '09:10:00');

        self::assertFalse($this->isSentBack(self::MERGE));
    }

    public function testAMergeRecordedForAnotherChangeOrProjectDoesNotCount(): void
    {
        $this->merged(self::HEAD, self::MERGE, ['change' => 'https://github.com/acme/widgets/pull/8']);
        $this->merged(self::HEAD, self::MERGE, ['project' => 'beta']);
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::HEAD, '09:10:00');

        self::assertFalse($this->isSentBack(self::MERGE));
    }

    public function testAMergeRecordedUnderAnotherSpellingOfThePullRequestCounts(): void
    {
        $this->merged(self::HEAD, self::MERGE, ['change' => 'https://github.com/Acme/Widgets/pull/7/']);
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::HEAD, '09:10:00');

        self::assertTrue($this->isSentBack(self::MERGE));
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
    }

    /**
     * @param array<string, string> $instead
     */
    private function merged(string $head, string $merged, array $instead = []): void
    {
        $this->append(LedgerEventKind::LandingMergePrepared, $instead + ['project' => 'alpha', 'change' => self::PULL, 'head' => $head, 'merged' => $merged, 'turn' => 1]);
    }

    private function decided(LedgerEventKind $kind, string $head, string $time): void
    {
        $this->append($kind, ['project' => 'alpha', 'change' => self::PULL, 'head' => $head, 'decided_at' => '2026-12-19T'.$time.'+00:00']);
    }

    private function isSentBack(string $commit): bool
    {
        return new SentBackWork($this->ledger, new WatchedHeads($this->ledger))->isIn(new Land('alpha', self::PULL, $commit, 1), $commit);
    }

    /**
     * @param array<string, int|string> $fields
     */
    private function append(LedgerEventKind $kind, array $fields): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode($fields, JSON_THROW_ON_ERROR)))->succeeded());
    }
}
