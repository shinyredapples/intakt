<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BlockerMerge;
use Intakt\Core\Build\Contract\BlockerMergeRoute;
use Intakt\Core\Build\Contract\OwedRework;
use Intakt\Core\Build\UseCase\ReworkPullRequest\BlockerMergeRequests;
use Intakt\Core\Build\UseCase\ReworkPullRequest\SentBackHead;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SentBackHead::class)]
final class SentBackHeadTest extends TestCase
{
    private const string ADDRESS = 'https://github.com/acme/app/pull/7';

    private InMemoryLedger $ledger;

    private CiGateEvidence $evidence;

    public function testAHeadWithAChangeRequestIsSentBack(): void
    {
        self::assertSame(OwedRework::SentBack, $this->sentBack(CiRunState::Succeeded, true)->reworkOwedOn('app', $this->change()));
    }

    public function testAHeadWithAFailedCheckIsSentBack(): void
    {
        self::assertSame(OwedRework::SentBack, $this->sentBack(CiRunState::Failed, false)->reworkOwedOn('app', $this->change()));
    }

    public function testAHeadWithPassingChecksAndNoChangeRequestIsNotSentBack(): void
    {
        self::assertNull($this->sentBack(CiRunState::Succeeded, false)->reworkOwedOn('app', $this->change()));
    }

    public function testAGreenHeadTheOwnerSentBackWithoutANoteIsSentBack(): void
    {
        $this->ownerDecided(LedgerEventKind::OwnerSentBackHead, 'a');

        self::assertSame(OwedRework::SentBack, $this->sentBack(CiRunState::Succeeded, false)->reworkOwedOn('app', $this->change()));
    }

    public function testAHeadTheOwnerApprovedAfterSendingItBackIsNotSentBack(): void
    {
        $this->ownerDecided(LedgerEventKind::OwnerSentBackHead, 'a');
        $this->ownerDecided(LedgerEventKind::OwnerApprovedHead, 'a');

        self::assertNull($this->sentBack(CiRunState::Succeeded, false)->reworkOwedOn('app', $this->change()));
    }

    public function testTheOwnersSendBackOfAnotherHeadDoesNotSendThisOneBack(): void
    {
        $this->ownerDecided(LedgerEventKind::OwnerSentBackHead, 'b');

        self::assertNull($this->sentBack(CiRunState::Succeeded, false)->reworkOwedOn('app', $this->change()));
    }

    public function testAHandedOnHeadWithAChangeRequestOwesItsMergeOfMainFirst(): void
    {
        $change = $this->change();
        self::assertTrue(new BlockerMergeRequests($this->ledger)->record(new BlockerMerge('app', $change->id, $change->head, $change->id, $change->head, 'audit'), BlockerMergeRoute::MergeMain));

        self::assertSame(OwedRework::MergeOfMain, $this->sentBack(CiRunState::Succeeded, true)->reworkOwedOn('app', $change));
    }

    public function testAHandedOnHeadWithAnUnexcusedFailureIsSentBackBeforeItsMergeOfMain(): void
    {
        $change = $this->change();
        self::assertTrue(new BlockerMergeRequests($this->ledger)->record(new BlockerMerge('app', $change->id, $change->head, $change->id, $change->head, 'audit'), BlockerMergeRoute::MergeMain));

        self::assertSame(OwedRework::SentBack, $this->sentBack(CiRunState::Failed, false)->reworkOwedOn('app', $change));
    }

    public function testAHandedOnHeadWhoseFailedGatesCannotBeReadFailsTheReadInsteadOfCountingAsExcused(): void
    {
        $change = $this->change();
        self::assertTrue(new BlockerMergeRequests($this->ledger)->record(new BlockerMerge('app', $change->id, $change->head, $change->id, $change->head, 'audit'), BlockerMergeRoute::Notice));
        $this->evidence = self::createStub(CiGateEvidence::class);
        $this->evidence->method('soleFailedGateOf')->willThrowException(ChangeNotFound::named($change->id));

        $this->expectException(ForgeReadFailed::class);

        $this->sentBack(CiRunState::Failed, false)->reworkOwedOn('app', $change);
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
        $this->evidence = self::createStub(CiGateEvidence::class);
    }

    private function sentBack(CiRunState $state, bool $asked): SentBackHead
    {
        $head = new CommitId(str_repeat('a', 40));
        $checks = self::createStub(HeadChecks::class);
        $checks->method('ciStateOf')->willReturn(new CiState($head, [new CiRun(new CiRunOrigin('ci', 'pull_request', new ChangeId(self::ADDRESS)), $state, new DateTimeImmutable('2026-11-10T10:00:00Z'))]));
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('areAskedOn')->willReturn($asked);

        return new SentBackHead($checks, $requests, new BlockerMergeRequests($this->ledger), $this->evidence, new WatchedHeads($this->ledger));
    }

    // Shaped as WatcherLedger records the owner's decision, because the rule reads only those rows.
    private function ownerDecided(LedgerEventKind $kind, string $head): void
    {
        $payload = ['project' => 'app', 'change' => self::ADDRESS, 'head' => str_repeat($head, 40), 'decided_at' => '2026-11-10T11:00:00+00:00', 'note' => ''];
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function change(): OpenChange
    {
        return new OpenChange(new ChangeId(self::ADDRESS), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-11-10T10:00:00Z'));
    }
}
