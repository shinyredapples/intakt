<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\BootHandOverRecovery;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\EarlyOwnerAskRecovery;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewCycleRecovery;
use Intakt\Core\Review\Contract\ReviewRoundRecovery;
use Intakt\Core\Review\Contract\SizeHandOverRecovery;
use Intakt\Core\Review\Contract\VerdictPublicationRecovery;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerDecisionReads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StatusMirrors;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

// Whole status passes over a rework that keeps the decision of the head the owner was asked on, because only their steps together say when the pull request counts as read, and landing trusts that mark.
#[CoversClass(StatusMirrors::class)]
#[CoversClass(OwnerApprovedHeads::class)]
#[UsesClass(OwnerDecisionReads::class)]
#[UsesClass(WatchedHeads::class)]
final class EarlierOwnerAnswersInAPassTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string ASKED = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string REWORK = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private RoundFixture $fixture;

    private LockFactory $locks;

    private RecordedStatusLabels $labels;

    private OpenChange $listed;

    private Ledger $read;

    /** @var Closure(): void */
    private Closure $question;

    /** @var Closure(): NewestOwnerDecision */
    private Closure $forge;

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function questionStepsThatEndEarly(): iterable
    {
        yield 'it failed before it read the head' => [static fn () => throw new ForgeReadFailed('GitHub is down.')];
        yield 'it failed after it read the head' => [static function (self $test): void {
            $test->showsTheDecision(self::REWORK);

            throw new ForgeReadFailed('GitHub is down.');
        }];
        yield 'it left the head unread for a busy lock' => [static function (): void {}];
    }

    /**
     * @param Closure(self): void $endsEarly
     */
    #[DataProvider('questionStepsThatEndEarly')]
    public function testAPullRequestCountsAsReadOnlyOnceAWholeQuestionStepShowedItsEarlierHeads(Closure $endsEarly): void
    {
        $this->approvedOnTheAskedHead();
        $this->forge = static fn (): NewestOwnerDecision => new NewestOwnerDecision(null, null, []);
        $this->question = fn () => $endsEarly($this);
        $watcher = $this->watcher();

        $first = [$this->isReadAfter($watcher), $this->isLabelReconciled()];
        $this->question = fn () => $this->showsTheDecision(self::REWORK);
        $retried = $this->isReadAfter($watcher);

        self::assertSame([[false, true], true, ProtectedAskState::Open], [$first, $retried, $this->answerAtTheRework()]);
    }

    // The other pass holds the lock of the question step and records its reading right after this pass read the ledger, because only that order pairs a list of earlier heads from before the reading with a check from after it.
    public function testAReadingAnotherPassRecordsAfterTheEarlierHeadsWereLookedUpLeavesThePullRequestUnread(): void
    {
        $this->approvedOnTheAskedHead();
        $this->forge = static fn (): NewestOwnerDecision => new NewestOwnerDecision(null, null, []);
        $this->question = static function (): void {};
        $this->read = $this->ledgerWithAReadingAfterItsFirstLookAtDecisions();
        $watcher = $this->watcher();

        $overtaken = [$this->isReadAfter($watcher), $this->answers()];
        $next = [$this->isReadAfter($watcher), $this->answers()];

        self::assertSame([[false, ['owner_approved_head']], [true, ['owner_approved_head', 'owner_approvals_voided']], ProtectedAskState::Open], [$overtaken, $next, $this->answerAtTheRework()]);
    }

    public function testAFailedReadOfAnEarlierHeadLeavesThePullRequestUnreadAndItsLabelReconciled(): void
    {
        $this->approvedOnTheAskedHead();
        $this->forge = static fn (): NewestOwnerDecision => throw new ForgeReadFailed('GitHub is down.');
        $watcher = $this->watcher();

        $failed = [$this->isReadAfter($watcher), $this->isLabelReconciled()];
        $this->forge = $this->approval(...);

        self::assertSame([[false, true], true], [$failed, $this->isReadAfter($watcher)]);
    }

    public function testAnAnswerOnAnEarlierHeadThatMeetsABusyLockLeavesThePullRequestUnread(): void
    {
        $this->forge = $this->approval(...);
        $watcher = $this->watcher();
        $held = new ChangePublications($this->locks)->tryToHold('alpha', self::PULL);
        self::assertNotNull($held);

        $whileHeld = [$this->isReadAfter($watcher), $this->answers()];
        $held->release();

        self::assertSame([[false, []], true, ['owner_approved_head']], [$whileHeld, $this->isReadAfter($watcher), $this->answers()]);
    }

    // The other pass inside this one's forge read, because that forces the approval into the ledger after the answer that lacks it was made.
    public function testAnApprovalAnotherPassRecordsWhileTheForgeAnswersIsNotTakenForWithdrawn(): void
    {
        $this->forge = function (): NewestOwnerDecision {
            $this->forge = $this->approval(...);
            $this->approvedHeads()->recordEarlierFor('alpha', $this->listed);

            return new NewestOwnerDecision(null, null, []);
        };

        $this->isReadAfter($this->watcher());

        self::assertSame([['owner_approved_head'], ProtectedAskState::Approved], [$this->answers(), $this->answerAtTheRework()]);
    }

    public function testAnOlderReadThatEndsAfterTheWithdrawalWasRecordedDoesNotBringTheApprovalBack(): void
    {
        $this->approvedOnTheAskedHead();
        $this->forge = function (): NewestOwnerDecision {
            $this->forge = static fn (): NewestOwnerDecision => new NewestOwnerDecision(null, null, []);
            $this->approvedHeads()->recordEarlierFor('alpha', $this->listed);

            return $this->approval();
        };

        $this->isReadAfter($this->watcher());

        self::assertSame([['owner_approved_head', 'owner_approvals_voided'], ProtectedAskState::Open], [$this->answers(), $this->answerAtTheRework()]);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->read = $this->fixture->ledger();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->labels = new RecordedStatusLabels();
        $this->question = fn () => $this->showsTheDecision(self::REWORK);
        $this->listed = $this->listedNow();
        $this->showsTheDecision(self::ASKED);
        $this->append(LedgerEventKind::OwnerAsked, self::ASKED, ['decision' => 'protected_paths:one']);
        // A round of the pull request, because only one with a round has a label.
        $this->fixture->entities->persist(new StartedRound('alpha', $this->listed, Uuid::v7()->toRfc4122()));
        $this->fixture->entities->flush();
    }

    private function approvedOnTheAskedHead(): void
    {
        $this->append(LedgerEventKind::OwnerApprovedHead, self::ASKED, ['decided_at' => '2026-10-30T09:00:00+00:00']);
    }

    private function ledgerWithAReadingAfterItsFirstLookAtDecisions(): Ledger
    {
        $isRead = false;
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback(function (Mentions $texts, LedgerEventKind ...$kinds) use (&$isRead): RecordedEvents {
            $lines = $this->fixture->ledger()->readOfKindsMentioning($texts, ...array_values($kinds));

            if (!$isRead && in_array(LedgerEventKind::OwnerDecisionsShown, $kinds, true)) {
                $isRead = true;
                $this->showsTheDecision(self::REWORK);
            }

            return $lines;
        });

        return $ledger;
    }

    private function watcher(): StatusMirrors
    {
        $entities = $this->fixture->entities;
        $logger = new NullLogger();
        $asks = self::createStub(EarlyOwnerAskRecovery::class);
        $asks->method('recoverFor')->willReturnCallback(fn () => ($this->question)());

        return new StatusMirrors(
            new FindChangedPullRequests(self::createStub(OpenChanges::class), new SeenListings($entities, new LockFactory(new InMemoryStore())), $logger),
            new StartedRounds($entities, new PendingHeads($entities, $this->fixture->clock), new DiscardedRounds(new RecordingCommandBus(), $logger)),
            new RoundStatusMirror(self::createStub(LatestRoundStatus::class), new LockFactory(new InMemoryStore()), $logger, $this->labels),
            $this->approvedHeads(),
            $asks,
            self::createStub(ReviewCycleRecovery::class),
            self::createStub(SizeHandOverRecovery::class),
            self::createStub(BootHandOverRecovery::class),
            self::createStub(VerdictPublicationRecovery::class),
            self::createStub(ReviewRoundRecovery::class),
            $logger,
        );
    }

    private function approvedHeads(): OwnerApprovedHeads
    {
        $approvals = self::createStub(OwnerApprovals::class);
        $approvals->method('newestDecisionOn')->willReturn(new NewestOwnerDecision(null));
        $approvals->method('newestDecisionsOnEarlier')->willReturnCallback(fn (): array => [self::ASKED => ($this->forge)()]);

        return new OwnerApprovedHeads(new WatchedHeads($this->read), $approvals, new ChangePublications($this->locks), new WatcherLedger($this->fixture->ledger()), self::createStub(Redactor::class), new OwnerDecisionReads(new ArrayAdapter(), $this->fixture->clock));
    }

    // One whole pass ten minutes later over a listing five minutes old, so the read is due and quiet.
    private function isReadAfter(StatusMirrors $watcher): bool
    {
        $this->fixture->clock->modify('+10 minutes');
        $this->listed = $this->listedNow();

        try {
            $watcher->reconcileAfter(new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', self::createStub(ChangeTexts::class), self::createStub(AuthorTrust::class)), fn () => $this->fixture->listOnly($this->listed));
        } catch (ForgeReadFailed $failure) {
            self::assertSame('GitHub is down.', $failure->getMessage());
        }

        return new ListedHeads($this->fixture->entities)->lastReadOf('alpha', self::PULL)?->coversTheOwnersDecision() ?? self::fail('The pull request is listed.');
    }

    private function listedNow(): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId(self::REWORK), $this->fixture->clock->now()->modify('-5 minutes'));
    }

    private function isLabelReconciled(): bool
    {
        return array_key_exists(self::PULL, $this->labels->labels);
    }

    private function showsTheDecision(string $head): void
    {
        $this->append(LedgerEventKind::OwnerDecisionsShown, $head, ['decisions' => [['decision' => 'protected_paths:one']]]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function append(LedgerEventKind $kind, string $head, array $fields): void
    {
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => $head, ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)))->succeeded());
    }

    private function answerAtTheRework(): ?ProtectedAskState
    {
        return new WatchedHeads($this->fixture->ledger())->protectedAskStateAt('alpha', self::PULL, self::REWORK);
    }

    private function approval(): NewestOwnerDecision
    {
        $at = new DateTimeImmutable('2026-10-30T09:00:00+00:00');

        return new NewestOwnerDecision(new OwnerHeadDecision(OwnerDecisionKind::Approval, $at), null, [$at]);
    }

    /**
     * @return list<string>
     */
    private function answers(): array
    {
        $lines = $this->fixture->ledger()->readOfKinds(LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerSentBackHead, LedgerEventKind::OwnerApprovalsVoided);

        return array_map(static fn (RecordedEvent $line): string => $line->event->kind->value, iterator_to_array($lines, false));
    }
}
