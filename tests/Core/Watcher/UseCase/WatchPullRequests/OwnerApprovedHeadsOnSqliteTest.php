<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\RunReviewRound\OwnerFindingsPublished;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\OwnerDecisionLines;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerDecisionReads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

// On SQLite through the stored rounds and the Doctrine ledger, because the order that decides is the ledger's append order between a round's publication and an approval.
#[CoversClass(OwnerApprovedHeads::class)]
#[CoversClass(WatchedHeads::class)]
#[CoversClass(OwnerDecisionLines::class)]
#[CoversClass(ProtectedAsk::class)]
#[UsesClass(ProtectedAskState::class)]
#[CoversClass(RoundLedger::class)]
#[CoversClass(ReviewRounds::class)]
#[CoversClass(WatcherLedger::class)]
#[UsesClass(OwnerDecisionReads::class)]
#[UsesClass(OwnerHeadDecision::class)]
#[UsesClass(OwnerFindingsPublished::class)]
#[UsesClass(ChangePublications::class)]
final class OwnerApprovedHeadsOnSqliteTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private RoundFixture $fixture;

    private LockFactory $locks;

    private MockClock $clock;

    /** @var Closure(): (NewestOwnerDecision|OwnerHeadDecision|null) */
    private Closure $forge;

    private int $reads = 0;

    public function testAnApprovalAfterThePublicationSettlesTheRoundOnce(): void
    {
        $this->publishedWithOpenOwnerFindings();
        $this->forge = $this->approvedAt(...);

        $this->pass();
        $this->pass();

        self::assertNull($this->awaitedRound());
        self::assertSame(['owner_approved_head 09:00:00'], $this->decisions());
    }

    public function testAnApprovalGivenBeforeAnyReviewStandsThroughEveryLaterRoundOfTheSameHead(): void
    {
        $this->forge = $this->approvedAt(...);
        $this->pass();

        $this->publishedWithOpenOwnerFindings();
        $this->pass();
        $this->askedForProtectedHead();
        $this->publishedWithOpenOwnerFindings();
        $this->pass();

        self::assertSame([null, ProtectedAskState::Approved], [$this->awaitedRound(), $this->protectedAsk()?->state]);
        self::assertSame(['owner_approved_head 09:00:00'], $this->decisions());
    }

    public function testANewerDecisionReplacesTheOneBeforeItOnce(): void
    {
        $this->askedForProtectedHead();
        $states = [];

        foreach ([$this->approvedAt(...), fn (): OwnerHeadDecision => $this->sentBackAt('09:10:00'), fn (): OwnerHeadDecision => $this->approvedAt('09:20:00')] as $answer) {
            $this->forge = $answer;
            $this->pass();
            $this->pass();
            $states[] = $this->protectedAsk()?->state;
        }

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::SentBack, ProtectedAskState::Approved], $states);
        self::assertSame(['owner_approved_head 09:00:00', 'owner_sent_back_head 09:10:00', 'owner_approved_head 09:20:00'], $this->decisions());
    }

    public function testASendBackLeavesTheOwnerFindingsOpen(): void
    {
        $round = $this->publishedWithOpenOwnerFindings();
        $this->forge = fn (): OwnerHeadDecision => $this->sentBackAt('09:10:00');

        $this->pass();

        self::assertSame($round, $this->awaitedRound());
    }

    public function testAnOlderReadThatEndsAfterANewerDecisionWasRecordedDoesNotReplaceIt(): void
    {
        // The second pass inside the first one's forge read, because that forces the order in which the newer decision is recorded before the older read takes the lock.
        $this->forge = function (): OwnerHeadDecision {
            $this->forge = fn (): OwnerHeadDecision => $this->sentBackAt('09:10:00');
            $this->pass();

            return $this->approvedAt();
        };

        $this->pass();

        self::assertSame(['owner_sent_back_head 09:10:00'], $this->decisions());
    }

    public function testAVoidedApprovalOpensTheOwnerFindingsAndTheAskAgain(): void
    {
        $this->askedForProtectedHead();
        $found = $this->publishedWithOpenOwnerFindings();
        $this->forge = $this->approvedAt(...);
        $this->pass();
        $this->forge = fn (): NewestOwnerDecision => new NewestOwnerDecision(null, $this->moment('09:00:00'));

        $this->pass();
        $this->pass();

        self::assertSame([$found, ProtectedAskState::Open], [$this->awaitedRound(), $this->protectedAsk()?->state]);
        self::assertSame(['owner_approved_head 09:00:00', 'owner_approvals_voided 09:00:00'], $this->decisions());
    }

    public function testAnOlderReadOfAnApprovalTheForgeVoidedSinceRecordsNoApproval(): void
    {
        // The second pass inside the first one's forge read, because that forces the void to be recorded before the older read takes the lock.
        $this->forge = function (): OwnerHeadDecision {
            $this->forge = fn (): NewestOwnerDecision => new NewestOwnerDecision(null, $this->moment('09:00:00'));
            $this->pass();

            return $this->approvedAt();
        };

        $this->pass();

        self::assertSame(['owner_approvals_voided 09:00:00'], $this->decisions());
    }

    public function testAVoidAlsoTakesAnApprovalAnEarlierReleaseRecorded(): void
    {
        $asked = $this->askedForProtectedHead();
        $this->recordedByAnEarlierRelease($asked);
        $before = $this->protectedAsk()?->state;
        $this->forge = fn (): NewestOwnerDecision => new NewestOwnerDecision(null, $this->moment('09:00:00'));

        $this->pass();

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::Open], [$before, $this->protectedAsk()?->state]);
    }

    public function testTwoOverlappingPassesRecordOneApproval(): void
    {
        $this->forge = function (): OwnerHeadDecision {
            $this->forge = $this->approvedAt(...);
            $this->pass();

            return $this->approvedAt();
        };

        $this->pass();

        self::assertSame([['owner_approved_head 09:00:00'], 2], [$this->decisions(), $this->reads]);
    }

    public function testAProtectedAskTheOwnerHasNotAnsweredStaysOpen(): void
    {
        $this->askedForProtectedHead();

        $this->pass();

        self::assertSame([ProtectedAskState::Open, []], [$this->protectedAsk()?->state, $this->decisions()]);
    }

    public function testTheNoteOfASendBackIsRecordedRedacted(): void
    {
        $this->forge = fn (): OwnerHeadDecision => $this->sentBackAt('09:10:00');

        $this->pass();

        $line = array_first(iterator_to_array($this->fixture->ledger()->readOfKind(LedgerEventKind::OwnerSentBackHead), false));
        self::assertInstanceOf(RecordedEvent::class, $line);
        self::assertSame('Drop [redacted].', PayloadFields::of($line)->text('note'));
    }

    public function testAnApprovalAnEarlierReleaseRecordedSettlesOnlyTheRoundItNames(): void
    {
        $asked = $this->askedForProtectedHead();
        $found = $this->publishedWithOpenOwnerFindings();
        $this->recordedByAnEarlierRelease($asked);

        self::assertSame([ProtectedAskState::Approved, $found], [$this->protectedAsk()?->state, $this->awaitedRound()]);
    }

    public function testAHeadWhoseDecisionWasReadIsNotReadAgainUntilItsUpdateTimeMoves(): void
    {
        $this->forge = $this->approvedAt(...);
        $heads = $this->approvedHeads();

        $heads->recordFor('alpha', $this->openAt('12:00:00'));
        $heads->recordFor('alpha', $this->openAt('12:00:00'));
        $before = $this->reads;
        $heads->recordFor('alpha', $this->openAt('12:01:00'));

        self::assertSame([1, 2], [$before, $this->reads]);
    }

    public function testAHeadWhoseDecisionWaitsForABusyLockIsReadAgainInTheNextPass(): void
    {
        $this->forge = $this->approvedAt(...);
        $heads = $this->approvedHeads();
        $held = new ChangePublications($this->locks)->tryToHold('alpha', self::PULL);
        self::assertNotNull($held);
        $whileHeld = $this->isReadBy($heads);
        $held->release();

        $afterwards = $this->isReadBy($heads);

        self::assertSame([false, true, ['owner_approved_head 09:00:00']], [$whileHeld, $afterwards, $this->decisions()]);
    }

    // The read crosses the quiet time while the forge answers, because a decision made after it began can still share the listed second.
    public function testAReadThatBeganInTheQuietTimeRecordsItsDecisionButTheHeadIsReadAgain(): void
    {
        $this->clock->modify('2026-10-30 12:01:59');
        $this->forge = function (): OwnerHeadDecision {
            $this->clock->sleep(1);

            return $this->approvedAt();
        };
        $heads = $this->approvedHeads();

        $answers = [$this->isReadBy($heads), $this->isReadBy($heads)];

        self::assertSame([[false, true], 2, ['owner_approved_head 09:00:00']], [$answers, $this->reads, $this->decisions()]);
    }

    public function testTheSamePublicationTakenAgainKeepsItsApproval(): void
    {
        $round = $this->publishedWithOpenOwnerFindings();
        $this->forge = $this->approvedAt(...);
        $this->pass();

        $this->publish($round, OwnerFindings::Open);

        self::assertNull($this->awaitedRound());
    }

    public function testAWithdrawnPublicationAwaitsNoApproval(): void
    {
        $this->publish($this->publishedWithOpenOwnerFindings(), OwnerFindings::None);

        self::assertNull($this->awaitedRound());
    }

    public function testAPublicationWithoutOpenOwnerFindingsAwaitsNoApproval(): void
    {
        $this->publish($this->fixture->startAtHead(self::PULL, $this->head()), OwnerFindings::None);

        self::assertNull($this->awaitedRound());
    }

    public function testOpenOwnerFindingsOfAnotherHeadAwaitNothingAtThisHead(): void
    {
        $this->publishedWithOpenOwnerFindings();

        self::assertNull(new WatchedHeads($this->fixture->ledger())->ownerFindingsOpenAt('alpha', self::PULL, str_repeat('d', 40)));
        self::assertNull(new WatchedHeads($this->fixture->ledger())->ownerFindingsOpenAt('beta', self::PULL, $this->head()));
    }

    public function testRecoveredOpenOwnerFindingsAwaitTheOwnersApproval(): void
    {
        $round = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($round, OwnerFindings::None);
        // Emptied, because a round published before migration Version20261213100000 holds them so.
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_owner_findings = NULL, published_owner_findings_at = NULL');

        self::assertTrue($this->fixture->transactions()->recoverOwnerFindings(Uuid::fromString($round), OwnerFindings::Open));

        self::assertSame($round, $this->awaitedRound());
    }

    public function testRecoveringAnOlderRoundWithoutOwnerFindingsLeavesANewerRoundOnTheSameHeadOpen(): void
    {
        $older = $this->publishedBeforeOwnerFindingsWereKept();
        $newer = $this->publishedWithOpenOwnerFindings();

        self::assertTrue($this->fixture->transactions()->recoverOwnerFindings(Uuid::fromString($older), OwnerFindings::None));

        self::assertSame($newer, $this->awaitedRound());
    }

    public function testRecoveringAnOlderOpenRoundLeavesTheApprovalOfANewerRoundOnTheSameHead(): void
    {
        $older = $this->publishedBeforeOwnerFindingsWereKept();
        $this->publishedWithOpenOwnerFindings();
        $this->forge = $this->approvedAt(...);
        $this->pass();

        self::assertTrue($this->fixture->transactions()->recoverOwnerFindings(Uuid::fromString($older), OwnerFindings::Open));

        self::assertNull($this->awaitedRound());
        self::assertSame(['owner_approved_head 09:00:00'], $this->decisions());
    }

    // The older round left under another spelling, as migration Version20261122100000 left some, because its own sequence holds no later round and only the canonical one does.
    public function testRecoveringARoundUnderAnOldSpellingLeavesTheNoneACanonicalRoundOfItsHeadPublished(): void
    {
        $older = $this->publishedBeforeOwnerFindingsWereKept();
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET change_ref = ? WHERE id = ?', [self::PULL.'#old', Uuid::fromString($older)->toBinary()]);
        $newer = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($newer, OwnerFindings::None);

        self::assertTrue($this->fixture->transactions()->recoverOwnerFindings(Uuid::fromString($older), OwnerFindings::Open));

        self::assertNull($this->awaitedRound());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->locks = new LockFactory(new InMemoryStore());
        $this->clock = new MockClock('2026-10-30 12:05:00');
        $this->forge = static fn (): ?OwnerHeadDecision => null;
    }

    private function publishedWithOpenOwnerFindings(): string
    {
        $round = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($round, OwnerFindings::Open);

        return $round;
    }

    // Emptied, because a round published before migration Version20261213100000 holds its owner findings so.
    private function publishedBeforeOwnerFindingsWereKept(): string
    {
        $round = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($round, OwnerFindings::None);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_owner_findings = NULL, published_owner_findings_at = NULL WHERE id = ?', [Uuid::fromString($round)->toBinary()]);

        return $round;
    }

    // With its round and without a time, because a release before #6023 recorded the approval of one review.
    private function recordedByAnEarlierRelease(string $round): void
    {
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::OwnerApprovedHead, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => $this->head(), 'round' => $round], JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function publish(string $round, OwnerFindings $ownerFindings): void
    {
        $rounds = $this->fixture->transactions();
        $rounds->recordPublication($rounds->stored($round), HeadStatus::Success, $ownerFindings);
    }

    private function approvedAt(string $time = '09:00:00'): OwnerHeadDecision
    {
        return new OwnerHeadDecision(OwnerDecisionKind::Approval, $this->moment($time));
    }

    private function moment(string $time): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat(DATE_ATOM, '2026-10-30T'.$time.'+00:00', new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);

        return $moment;
    }

    // Through a reader of its own, so every pass reads the forge.
    private function pass(): void
    {
        $this->approvedHeads()->recordFor('alpha', $this->openAt('12:00:00'));
    }

    // Both steps of a pass, because only the second says whether the pull request counts as read.
    private function isReadBy(OwnerApprovedHeads $heads): bool
    {
        $heads->recordFor('alpha', $this->openAt('12:00:00'));

        return $heads->recordEarlierFor('alpha', $this->openAt('12:00:00'));
    }

    private function approvedHeads(): OwnerApprovedHeads
    {
        $ledger = $this->fixture->ledger();
        $approvals = self::createStub(OwnerApprovals::class);
        $approvals->method('newestDecisionOn')->willReturnCallback(function (): NewestOwnerDecision {
            ++$this->reads;
            $answer = ($this->forge)();

            return $answer instanceof NewestOwnerDecision ? $answer : new NewestOwnerDecision($answer);
        });
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnCallback(static fn (string $text): string => str_replace('hunter2', '[redacted]', $text));

        return new OwnerApprovedHeads(new WatchedHeads($ledger), $approvals, new ChangePublications($this->locks), new WatcherLedger($ledger), $redactor, new OwnerDecisionReads(new ArrayAdapter(), $this->clock));
    }

    private function openAt(string $updated): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId($this->head()), $this->moment($updated));
    }

    private function sentBackAt(string $time): OwnerHeadDecision
    {
        return new OwnerHeadDecision(OwnerDecisionKind::Changes, $this->moment($time), 'Drop hunter2.');
    }

    // As the publisher writes it, because the status of a protected head reads the line.
    private function askedForProtectedHead(): string
    {
        $round = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($round, OwnerFindings::None);
        $this->fixture->askTheOwnerAt(self::PULL, $this->head(), $round);

        return $round;
    }

    private function protectedAsk(): ?ProtectedAsk
    {
        return new WatchedHeads($this->fixture->ledger())->protectedAskAt('alpha', self::PULL, $this->head());
    }

    private function awaitedRound(): ?string
    {
        return new WatchedHeads($this->fixture->ledger())->ownerFindingsOpenAt('alpha', self::PULL, $this->head());
    }

    /**
     * @return list<string>
     */
    private function decisions(): array
    {
        $lines = iterator_to_array($this->fixture->ledger()->readOfKindsMentioning(new Mentions($this->head()), LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerSentBackHead, LedgerEventKind::OwnerApprovalsVoided), false);

        return array_map(static fn (RecordedEvent $line): string => $line->event->kind->value.' '.substr(PayloadFields::of($line)->text('decided_at') ?? PayloadFields::of($line)->text('voided_until') ?? '', 11, 8), $lines);
    }

    private function head(): string
    {
        return str_repeat('a', 40);
    }
}
