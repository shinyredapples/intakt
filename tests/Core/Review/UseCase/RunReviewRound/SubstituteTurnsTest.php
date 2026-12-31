<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\CountedVotes;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\AwaitingReviewerAnswers;
use Intakt\Core\Review\UseCase\RunReviewRound\CertainRejection;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewedHeads;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\SubstituteTurns;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Plugin\Vendor\Contract\SubstituteRequired;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;

// The deliveries are made one by one in the order each test names, so no order of the reviewers' answers depends on timing.
#[Group('persistence')]
#[CoversClass(SubstituteTurns::class)]
#[CoversClass(CertainRejection::class)]
#[CoversClass(ReviewedHeads::class)]
#[CoversClass(AwaitingReviewerAnswers::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(RoundReviewer::class)]
#[UsesClass(CountedVotes::class)]
#[UsesClass(ReviewerLeases::class)]
#[UsesClass(ReviewerPanels::class)]
#[UsesClass(SubstituteRequired::class)]
final class SubstituteTurnsTest extends KernelTestCase
{
    private const string FIRST = 'Look at part 1.';
    private const string SECOND = 'Look at part 2.';
    private const string THIRD = 'Look at part 3.';

    private RoundFixture $fixture;

    private ?TemporaryRepository $checkout = null;

    public function testAReviewerOutBesideARejectionEndsBlockedWithoutASubstitute(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::SECOND], [self::FIRST => self::changes(Severity::P2)]);

        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);

        self::assertSame([], $vendor->substituted);
        self::assertSame([ReviewerState::Verdict, ReviewerState::Blocked], $this->states());
        self::assertSame(SubstituteTurns::SKIPPED, $this->reviewer(1)->failure());
        self::assertFalse($this->reviewer(1)->owesCatchUp());
        self::assertSame(RoundState::Complete, $this->fixture->storedRounds()[0]->state());
    }

    public function testAReviewerOutBeforeTheOtherAnswersWaitsThirtySecondsWithoutASubstitute(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::FIRST]);

        $waiting = $this->waitOf(0, $vendor);

        self::assertSame(30_000, $waiting->getRetryDelay());
        self::assertSame([], $vendor->substituted);
        self::assertSame([ReviewerState::Queued, ReviewerState::Queued], $this->states());
        self::assertSame(0, $this->recorded(LedgerEventKind::ReviewerBlocked));
    }

    public function testAWaitingReviewerIsNotStartedAgainWhileTheOtherHasNotAnswered(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::FIRST]);
        $this->waitOf(0, $vendor);
        $this->fixture->takeAndStop($this->fixture->bus->messages[1]);

        $this->waitOf(0, $vendor);

        self::assertSame(2, $this->recorded(LedgerEventKind::ReviewerStarted));
        self::assertFalse($this->reviewer(0)->hasRestarted());
    }

    public function testARejectionAfterTheWaitBeganEndsTheWaitingReviewerWithoutASubstitute(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::FIRST], [self::SECOND => self::changes(Severity::P2)]);
        $this->waitOf(0, $vendor);

        $this->deliver(1, $vendor);
        $this->deliver(0, $vendor);

        self::assertSame([], $vendor->substituted);
        self::assertSame([ReviewerState::Blocked, ReviewerState::Verdict], $this->states());
        self::assertSame(SubstituteTurns::SKIPPED, $this->reviewer(0)->failure());
        self::assertSame(0, $this->recorded(LedgerEventKind::CatchUpOwed));
        self::assertSame(RoundState::Complete, $this->fixture->storedRounds()[0]->state());
    }

    public function testAnApprovalLetsTheWaitingReviewerGoToItsSubstituteWhichOwesACatchUp(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::FIRST]);
        $this->waitOf(0, $vendor);

        $this->deliver(1, $vendor);
        $this->deliver(0, $vendor);

        self::assertSame([self::FIRST], $vendor->substituted);
        self::assertTrue($this->reviewer(0)->owesCatchUp());
        self::assertSame(1, $this->recorded(LedgerEventKind::CatchUpOwed));
        self::assertSame(RoundState::Complete, $this->fixture->storedRounds()[0]->state());
    }

    public function testAReviewerThatFailedBesideTheWaitingOneIsNoRejection(): void
    {
        $this->fixture->start(2);
        $vendor = new OwnModelOutForRole(new VerdictPerRole(failures: [self::SECOND => new RuntimeException('gone')]), [self::FIRST]);
        $this->waitOf(0, $vendor);

        $this->deliver(1, $vendor);
        $this->deliver(0, $vendor);

        self::assertSame([ReviewerState::Verdict, ReviewerState::Failed], $this->states());
        self::assertSame([self::FIRST], $vendor->substituted);
    }

    public function testReviewersThatAllNeedASubstituteDoNotWaitForEachOther(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::FIRST, self::SECOND]);
        $this->waitOf(0, $vendor);

        $this->deliver(1, $vendor);
        $this->deliver(0, $vendor);

        self::assertSame([self::SECOND, self::FIRST], $vendor->substituted);
        self::assertSame([ReviewerState::Verdict, ReviewerState::Verdict], $this->states());
    }

    public function testASubstitutesRejectionSparesTheOtherReviewersSubstituteToo(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::FIRST, self::SECOND], [self::SECOND => self::changes(Severity::P2)]);
        $this->waitOf(0, $vendor);

        $this->deliver(1, $vendor);
        $this->deliver(0, $vendor);

        self::assertSame([self::SECOND], $vendor->substituted);
        self::assertSame(ReviewerState::Blocked, $this->reviewer(0)->state());
    }

    public function testAReviewerWhoseOwnModelIsBackAnswersItselfBesideTheRejection(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::FIRST], [self::SECOND => self::changes(Severity::P2)]);
        $this->waitOf(0, $vendor);
        $this->deliver(1, $vendor);
        $vendor->out = [];

        $this->deliver(0, $vendor);

        self::assertSame([], $vendor->substituted);
        self::assertSame([ReviewerState::Verdict, ReviewerState::Verdict], $this->states());
        self::assertFalse($this->reviewer(0)->owesCatchUp());
    }

    // The verdict step may count such a changes verdict as an approval, and the round would then end blocked with nothing sent to the builder.
    #[DataProvider('changesThatMayCountAsApproval')]
    public function testChangesTheVerdictStepMayCountAsApprovalKeepTheSubstitute(Finding $finding): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::SECOND], [self::FIRST => new Verdict(Decision::Changes, [$finding], [], [])]);

        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);

        self::assertSame([self::SECOND], $vendor->substituted);
    }

    /**
     * @return iterable<string, array{Finding}>
     */
    public static function changesThatMayCountAsApproval(): iterable
    {
        yield 'only a P3' => [new Finding('A', Severity::P3, 'src/Thing.php', 3, null, 'Rename it.', FixableBy::Developer, false, null, null)];
        yield 'only a claim that a name is missing' => [new Finding('A', Severity::P2, 'src/Thing.php', 3, null, 'Thing::run() does not exist.', FixableBy::Developer, false, null, null, search_target: new SearchTarget(SearchTargetKind::Name, 'Thing::run'))];
    }

    public function testAP2RejectionAMajorityMayOutvoteKeepsTheSubstituteWhoseVoteDecides(): void
    {
        $this->fixture->startAtHeadUnder(RoundFixture::CHANGE, SampleIdentity::HEAD, QuorumPolicy::Majority);
        $vendor = $this->outFor([self::THIRD], [self::FIRST => self::changes(Severity::P2)]);
        $this->deliver(0, $vendor);
        $this->waitOf(2, $vendor);

        $this->deliver(1, $vendor);
        $this->deliver(2, $vendor);

        self::assertSame([self::THIRD], $vendor->substituted);
    }

    public function testASecondRejectionAMajorityCannotOutvoteSkipsTheSubstitute(): void
    {
        $this->fixture->startAtHeadUnder(RoundFixture::CHANGE, SampleIdentity::HEAD, QuorumPolicy::Majority);
        $vendor = $this->outFor([self::THIRD], [self::FIRST => self::changes(Severity::P2), self::SECOND => self::changes(Severity::P2)]);
        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);

        $this->deliver(2, $vendor);

        self::assertSame([], $vendor->substituted);
        self::assertSame(ReviewerState::Blocked, $this->reviewer(2)->state());
    }

    // An approval that still lists a P1 is published as changes, so the quorum cannot outvote it.
    public function testAP1RejectionSkipsTheSubstituteUnderAMajorityToo(): void
    {
        $this->fixture->startAtHeadUnder(RoundFixture::CHANGE, SampleIdentity::HEAD, QuorumPolicy::Majority);
        $vendor = $this->outFor([self::THIRD], [self::FIRST => self::changes(Severity::P1)]);
        $this->deliver(0, $vendor);

        $this->deliver(2, $vendor);

        self::assertSame([], $vendor->substituted);
        self::assertSame([ReviewerState::Verdict, ReviewerState::Queued, ReviewerState::Blocked], $this->states());
    }

    // The verdict step drops a finding that quotes only code outside the change, and the round would then end blocked with nothing sent to the builder.
    public function testAP2ThatQuotesOnlyCodeOutsideTheChangeKeepsTheSubstitute(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::SECOND], [self::FIRST => self::quoting(Severity::P2, 'Missing::guard()')]);
        $this->waitOf(1, $vendor);

        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);

        self::assertSame([self::SECOND], $vendor->substituted);
    }

    // The verdict step may defer it, although the change holds one of its names, so the rejection is not certain.
    public function testAP2AboutAnUnchangedLineKeepsTheSubstitute(): void
    {
        $this->checkOutHead("new Ghost();\n");
        $this->fixture->start(2);
        $vendor = $this->outFor([self::SECOND], [self::FIRST => self::aboutAnUnchangedLine()]);
        $this->waitOf(1, $vendor);

        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);

        self::assertSame([self::SECOND], $vendor->substituted);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namedFilesWithoutTheWholeQuote(): iterable
    {
        yield 'holding none of its names' => ["return 0;\n"];
        yield 'holding one of its names' => ["new Order();\n"];
    }

    #[DataProvider('namedFilesWithoutTheWholeQuote')]
    public function testAP2WhoseQuoteTheNamedFileLacksButTheChangeHoldsStaysACertainRejection(string $order): void
    {
        $this->checkOutHead($order);
        $this->fixture->start(2);
        $vendor = $this->outFor([self::SECOND], [self::FIRST => self::aboutAnUnchangedLine()]);

        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);

        self::assertSame([], $vendor->substituted);
    }

    public function testAP1ThatQuotesOnlyCodeOutsideTheChangeKeepsTheSubstituteAMajorityNeeds(): void
    {
        $this->fixture->startAtHeadUnder(RoundFixture::CHANGE, SampleIdentity::HEAD, QuorumPolicy::Majority);
        $vendor = $this->outFor([self::THIRD], [self::FIRST => self::quoting(Severity::P1, 'Missing::guard()')]);
        $this->waitOf(2, $vendor);

        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);
        $this->deliver(2, $vendor);

        self::assertSame([self::THIRD], $vendor->substituted);
    }

    // Not certain, because the head may refute the claim and a majority may outvote the P2 left beside it.
    public function testAP1ClaimOfAMissingNameBesideAP2KeepsTheSubstituteAMajorityNeeds(): void
    {
        $claim = new Finding('B', Severity::P1, 'src/Thing.php', 3, null, 'Thing::run() does not exist.', FixableBy::Developer, false, null, null, search_target: new SearchTarget(SearchTargetKind::Name, 'Thing::run'));
        $this->fixture->startAtHeadUnder(RoundFixture::CHANGE, SampleIdentity::HEAD, QuorumPolicy::Majority);
        $vendor = $this->outFor([self::THIRD], [self::FIRST => new Verdict(Decision::Changes, [$claim, ...self::changes(Severity::P2)->findings], [], [])]);
        $this->waitOf(2, $vendor);

        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);
        $this->deliver(2, $vendor);

        self::assertSame([self::THIRD], $vendor->substituted);
    }

    #[TestWith(['new'], 'in the diff')]
    #[TestWith(['dispatch()'], 'only in a file the diff touches')]
    public function testAP2ThatQuotesCodeOfTheChangeSkipsTheSubstitute(string $quoted): void
    {
        $this->fixture->startWithDiffAtHead(RoundFixture::CHANGE, SampleIdentity::HEAD, RoundFixture::DIFF_OF_RECORDING_BUS);
        $vendor = $this->outFor([self::SECOND], [self::FIRST => self::quoting(Severity::P2, $quoted)]);
        $this->waitOf(1, $vendor);

        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);

        self::assertSame([], $vendor->substituted);
        self::assertSame(ReviewerState::Blocked, $this->reviewer(1)->state());
    }

    public function testALoneProvenP2RejectionOnTheSecondHeadKeepsTheSubstituteWhoseApprovalConverges(): void
    {
        $this->judgeAFirstHead();
        $this->fixture->startAtHead(RoundFixture::CHANGE, SampleIdentity::NEW_HEAD);
        $vendor = $this->outFor([self::FIRST], [self::SECOND => self::proven(Severity::P2)]);
        $this->waitOf(2, $vendor);

        $this->deliver(3, $vendor);
        $this->deliver(2, $vendor);
        $this->judgeLast($vendor);

        self::assertSame([self::FIRST], $vendor->substituted);
        self::assertSame([Decision::Approve, Decision::Approve], $this->countedVotes());
    }

    public function testAProvenP2RejectionOnTheFirstHeadSkipsTheSubstitute(): void
    {
        $this->fixture->start(2);
        $vendor = $this->outFor([self::SECOND], [self::FIRST => self::proven(Severity::P2)]);

        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);

        self::assertSame([], $vendor->substituted);
    }

    // The split takes none of these for an approval, so the head goes back whatever a substitute says.
    #[DataProvider('rejectionsNoSplitTurns')]
    public function testARejectionTheSplitCannotTurnSkipsTheSubstituteOnTheSecondHead(Verdict $rejection): void
    {
        $this->judgeAFirstHead();
        $this->fixture->startAtHead(RoundFixture::CHANGE, SampleIdentity::NEW_HEAD);
        $vendor = $this->outFor([self::SECOND], [self::FIRST => $rejection]);

        $this->deliver(2, $vendor);
        $this->deliver(3, $vendor);

        self::assertSame([], $vendor->substituted);
        self::assertSame(ReviewerState::Blocked, $this->reviewer(3)->state());
    }

    /**
     * @return iterable<string, array{Verdict}>
     */
    public static function rejectionsNoSplitTurns(): iterable
    {
        yield 'a P2 without a proof that the reviewer read the change' => [self::changes(Severity::P2)];
        yield 'a proven P1' => [self::proven(Severity::P1)];
        yield 'a proven tagged P2' => [self::proven(Severity::P2, FindingTag::Security)];
    }

    public function testTwoProvenP2RejectionsOnTheSecondHeadSkipTheSubstitute(): void
    {
        $this->judgeAFirstHead();
        $this->fixture->startAtHeadUnder(RoundFixture::CHANGE, SampleIdentity::NEW_HEAD, QuorumPolicy::All);
        $vendor = $this->outFor([self::THIRD], [self::FIRST => self::proven(Severity::P2), self::SECOND => self::proven(Severity::P2)]);
        $this->deliver(2, $vendor);
        $this->deliver(3, $vendor);

        $this->deliver(4, $vendor);

        self::assertSame([], $vendor->substituted);
    }

    public function testAnOnlyReviewerGoesToItsSubstituteAtOnce(): void
    {
        $this->fixture->start(1);
        $vendor = $this->outFor([self::FIRST]);

        $this->deliver(0, $vendor);

        self::assertSame([self::FIRST], $vendor->substituted);
        self::assertSame(1, $this->recorded(LedgerEventKind::ReviewerStarted));
    }

    public function testAnAttemptAnotherWorkerTookOverNeverGoesToASubstitute(): void
    {
        $this->fixture->start(1);
        $overtaken = function (): void {
            $this->fixture->clock->sleep(RoundReviewer::REVIEW_CEILING_SECONDS + 1);
            $this->fixture->takeAndStop($this->fixture->bus->messages[0]);
        };
        $vendor = new OwnModelOutForRole(new VerdictPerRole(), [self::FIRST], $overtaken);

        $this->deliver(0, $vendor);

        self::assertSame([], $vendor->substituted);
        self::assertSame(ReviewerState::Running, $this->reviewer(0)->state());
        self::assertFalse($this->reviewer(0)->needsSubstitute());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    protected function tearDown(): void
    {
        $this->checkout?->remove();
        parent::tearDown();
    }

    private function checkOutHead(string $order): void
    {
        $this->checkout = new TemporaryRepository();
        $this->checkout->commitFile('src/Order.php', $order);
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]), $this->checkout->path);
    }

    // On an untouched file and sharing the name `new` with the diff, because the quote check alone would keep it as certain.
    private static function aboutAnUnchangedLine(): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('A', Severity::P2, 'src/Order.php', 1, null, '`new Ghost()` still skips the guard.', FixableBy::Developer, false, 'The task asks for the guard.', null)], [], []);
    }

    // Names a requirement, because without one a finding new on a later head is lowered to a P3.
    private static function changes(Severity $severity, FindingTag ...$tags): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('A', $severity, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Developer, false, 'The task asks for the guard.', null, tags: array_values($tags))], [], []);
    }

    private static function quoting(Severity $severity, string $code): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('A', $severity, 'src/Thing.php', 3, null, sprintf('`%s` skips the guard.', $code), FixableBy::Developer, false, 'The task asks for the guard.', null)], [], []);
    }

    /**
     * @param list<string>           $out
     * @param array<string, Verdict> $verdicts
     */
    private function outFor(array $out, array $verdicts = []): OwnModelOutForRole
    {
        return new OwnModelOutForRole(new VerdictPerRole($verdicts), $out);
    }

    private function deliver(int $reviewer, Vendor $vendor): void
    {
        $this->fixture->deliver($this->fixture->bus->messages[$reviewer], $vendor);
    }

    private function waitOf(int $reviewer, Vendor $vendor): AwaitingReviewerAnswers
    {
        try {
            $this->deliver($reviewer, $vendor);
        } catch (AwaitingReviewerAnswers $waiting) {
            return $waiting;
        }

        self::fail('The reviewer did not wait for the others.');
    }

    /**
     * @return list<ReviewerState>
     */
    private function states(): array
    {
        return array_map(fn (ReviewWithReviewer $message): ReviewerState => $this->fixture->reviewer($message->reviewerId)->state(), $this->fixture->bus->messages);
    }

    private function reviewer(int $number): RoundReviewer
    {
        return $this->fixture->reviewer($this->fixture->bus->messages[$number]->reviewerId);
    }

    private function recorded(LedgerEventKind $kind): int
    {
        return count(array_filter($this->fixture->ledgerKinds(), static fn (LedgerEventKind $recorded): bool => $kind === $recorded));
    }

    private function judgeAFirstHead(): void
    {
        $this->fixture->start(2);
        $vendor = new VerdictPerRole([self::FIRST => self::changes(Severity::P1)]);
        $this->deliver(0, $vendor);
        $this->deliver(1, $vendor);
        $this->judgeLast($vendor);
    }

    private static function proven(Severity $severity, FindingTag ...$tags): Verdict
    {
        return self::changes($severity, ...$tags)->provedBy(ApprovalProof::CheckoutRead);
    }

    private function judgeLast(Vendor $vendor): void
    {
        $judging = array_last($this->fixture->judgings());
        self::assertInstanceOf(DecideRound::class, $judging);
        $this->fixture->judge($vendor)($judging);
    }

    /**
     * @return list<Decision>
     */
    private function countedVotes(): array
    {
        $reading = new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([]));

        return array_values($reading->votesOf($this->reviewer(3)->round()->id()->toRfc4122()));
    }
}
