<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubOwnerApprovals;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

// From GitHub's recorded answers through the real reader to the ledger, because what a dismissed review or an edited comment does to a decision already recorded shows only where the two meet.
#[CoversClass(GitHubOwnerApprovals::class)]
#[CoversClass(OwnerApprovedHeads::class)]
#[CoversClass(WatchedHeads::class)]
#[CoversClass(WatcherLedger::class)]
final class OwnerDecisionsRecordedOverGitHubTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/8';
    private const string HEAD = '2222222222222222222222222222222222222222';
    private const string OTHER = '3333333333333333333333333333333333333333';
    private const string LATER = '4444444444444444444444444444444444444444';
    private const string OWNER = RecordedOwnerDecisions::OWNER;

    private RecordedOwnerDecisions $pull;

    private RoundFixture $fixture;

    public function testWordsForAnotherHeadOrOfAnotherAccountRecordNothing(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::OTHER, '2026-11-25T09:00:00Z');
        $this->pull->commented(self::OWNER, 'changes '.self::OTHER, '2026-11-25T09:00:00Z');
        $this->pull->commented(RecordedTrust::WRITER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');
        $this->pull->reviewed('APPROVED', '2026-11-25T09:00:00Z', ['commit_id' => self::OTHER]);

        $this->pass();

        self::assertSame([], $this->recorded());
    }

    public function testEachNewerDecisionIsRecordedOnceForExactlyItsHead(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');
        $this->pass();
        $this->pass();
        $this->pull->commented(self::OWNER, 'changes '.self::HEAD.' Rename the option.', '2026-11-25T09:10:00Z');
        $this->pass();
        $this->pass();
        $this->pull->reviewed('APPROVED', '2026-11-25T09:20:00Z');
        $this->pass();
        $this->pass();
        $this->pass(self::OTHER);

        self::assertSame(['owner_approved_head 2222 09:00:00', 'owner_sent_back_head 2222 09:10:00 Rename the option.', 'owner_approved_head 2222 09:20:00'], $this->recorded());
        self::assertSame(['approval', null], [$this->standing(), $this->standing(self::OTHER)]);
    }

    public function testAnApprovalStandsNoLongerOnceItsReviewIsDismissedAfterItWasRecorded(): void
    {
        $this->pull->reviewed('APPROVED', '2026-11-25T09:00:00Z');
        $this->pass();
        $this->pull->reviews = [];
        $this->pull->reviewed('DISMISSED', '2026-11-25T09:00:00Z');
        $this->pass();
        $this->pass();

        self::assertSame([null, ['owner_approved_head 2222 09:00:00', 'owner_approvals_voided 2222 09:00:00']], [$this->standing(), $this->recorded()]);
    }

    public function testARecordedApproveCommentStandsNoLongerOnceALaterReviewOfTheOwnerWasDismissed(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');
        $this->pass();
        $this->pull->reviewed('DISMISSED', '2026-11-25T09:10:00Z');
        $this->pass();

        self::assertNull($this->standing());
    }

    public function testAnApprovalAfterTheDismissedReviewStandsAgain(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');
        $this->pass();
        $this->pull->reviewed('DISMISSED', '2026-11-25T09:10:00Z');
        $this->pass();
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:20:00Z');
        $this->pass();

        self::assertSame(['approval', 'owner_approved_head 2222 09:20:00'], [$this->standing(), array_last($this->recorded())]);
    }

    public function testASendBackBeforeAVoidedApprovalStandsAgain(): void
    {
        $this->pull->commented(self::OWNER, 'changes '.self::HEAD.' Rename the option.', '2026-11-25T09:00:00Z');
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:10:00Z');
        $this->pass();
        $this->pull->reviewed('DISMISSED', '2026-11-25T09:15:00Z');
        $this->pass();
        $this->pass();

        self::assertSame(['changes', ['owner_approved_head 2222 09:10:00', 'owner_approvals_voided 2222 09:15:00', 'owner_sent_back_head 2222 09:00:00 Rename the option.']], [$this->standing(), $this->recorded()]);
    }

    public function testARecordedSendBackKeepsItsNoteWhenItsCommentIsEdited(): void
    {
        $this->pull->commented(self::OWNER, 'changes '.self::HEAD.' Rename it.', '2026-11-25T09:00:00Z');
        $this->pass();
        $this->pull->comments = [];
        $this->pull->editedOwnerComment('changes '.self::HEAD.' Drop the tests.', '2026-11-25T09:00:00Z', '2026-11-25T09:05:00Z');
        $this->pass();
        $this->pass();

        self::assertSame(['changes', ['owner_sent_back_head 2222 09:00:00 Rename it.']], [$this->standing(), $this->recorded()]);
    }

    public function testAnOlderCommentEditedIntoASendBackLeavesARecordedApprovalStanding(): void
    {
        $this->pull->reviewed('APPROVED', '2026-11-25T09:00:00Z');
        $this->pass();
        $this->pull->editedOwnerComment('changes '.self::HEAD.' Stop.', '2026-11-25T08:30:00Z', '2026-11-25T09:05:00Z');
        $this->pass();

        self::assertSame(['approval', ['owner_approved_head 2222 09:00:00']], [$this->standing(), $this->recorded()]);
    }

    public function testOnlyTheNewCommentTheOwnerWritesAfterAnEditedOneIsRecorded(): void
    {
        $this->pull->editedOwnerComment('changes '.self::HEAD.' Rename it.', '2026-11-25T08:30:00Z', '2026-11-25T08:40:00Z');
        $this->pass();
        $this->pull->commented(self::OWNER, 'changes '.self::HEAD.' Rename the option.', '2026-11-25T09:00:00Z');
        $this->pass();

        self::assertSame(['owner_sent_back_head 2222 09:00:00 Rename the option.'], $this->recorded());
    }

    /**
     * @return iterable<string, array{Closure(RecordedOwnerDecisions): void, Closure(RecordedOwnerDecisions): void, ?string}>
     */
    public static function approvalsBesideAReviewThatLosesItsCommit(): iterable
    {
        $at = '2026-11-25T09:00:00Z';

        yield 'the review itself is the approval' => [
            static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $at),
            static function (RecordedOwnerDecisions $pull) use ($at): void {
                $pull->reviews = [];
                $pull->reviewed('APPROVED', $at, ['commit_id' => null]);
            },
            'approval',
        ];
        yield 'the approval is a deleted comment of the same second' => [
            static function (RecordedOwnerDecisions $pull) use ($at): void {
                $pull->reviewed('APPROVED', $at, ['commit_id' => self::OTHER]);
                $pull->commented(self::OWNER, 'approve '.self::HEAD, $at);
            },
            static function (RecordedOwnerDecisions $pull) use ($at): void {
                [$pull->reviews, $pull->comments] = [[], []];
                $pull->reviewed('APPROVED', $at, ['commit_id' => null]);
            },
            null,
        ];
    }

    // Through the ledger, because only the recorded line still says in which review the approval was given.
    /**
     * @param Closure(RecordedOwnerDecisions): void $approve
     * @param Closure(RecordedOwnerDecisions): void $loseTheCommit
     */
    #[DataProvider('approvalsBesideAReviewThatLosesItsCommit')]
    public function testAnApprovalOnAnEarlierHeadIsKeptByItsOwnReviewOnlyAndNotByOneOfTheSameSecond(Closure $approve, Closure $loseTheCommit, ?string $standing): void
    {
        $shown = ['decisions' => [['decision' => 'protected_paths:one']]];
        $this->append(LedgerEventKind::OwnerDecisionsShown, self::HEAD, $shown);
        $this->append(LedgerEventKind::OwnerAsked, self::HEAD, ['decision' => 'protected_paths:one']);
        $approve($this->pull);
        $this->pass();
        $before = $this->standing();
        $this->append(LedgerEventKind::OwnerDecisionsShown, self::LATER, $shown);
        $loseTheCommit($this->pull);
        $this->pass(self::LATER);

        self::assertSame(['approval', $standing], [$before, $this->standing()]);
    }

    protected function setUp(): void
    {
        $this->pull = new RecordedOwnerDecisions('acme/widget', 8, self::HEAD);
        $this->fixture = new RoundFixture(self::getContainer());
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function append(LedgerEventKind $kind, string $head, array $fields): void
    {
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => $head, ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)))->succeeded());
    }

    private function pass(string $head = self::HEAD): void
    {
        $redactor = self::getContainer()->get(Redactor::class);
        self::assertInstanceOf(Redactor::class, $redactor);

        $this->pull->recordIn($this->fixture->ledger(), $redactor, $head);
    }

    private function standing(string $head = self::HEAD): ?string
    {
        return new WatchedHeads($this->fixture->ledger())->ownerDecisionOn(new ListedHead('alpha', self::PULL, $head))?->kind->value;
    }

    // Of every head of the project and in append order, so a line for a wrong head shows too.
    /**
     * @return list<string>
     */
    private function recorded(): array
    {
        $owners = array_filter(LedgerEventKind::cases(), static fn (LedgerEventKind $kind): bool => str_starts_with($kind->value, 'owner_'));
        $lines = iterator_to_array($this->fixture->ledger()->readOfKindsMentioning(new Mentions('"project":"alpha"'), ...array_values($owners)), false);

        return array_map(static function (RecordedEvent $line): string {
            $fields = PayloadFields::of($line);

            return rtrim(sprintf('%s %s %s %s', $line->event->kind->value, substr($fields->text('head') ?? '', 0, 4), substr($fields->text('decided_at') ?? $fields->text('voided_until') ?? '', 11, 8), $fields->text('note') ?? ''));
        }, $lines);
    }
}
