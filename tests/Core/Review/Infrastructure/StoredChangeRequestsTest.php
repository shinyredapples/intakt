<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\RedCiSentBack;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\CycleTally;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\UseCase\MarkVerdictsStale\MarkVerdictsStaleHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

#[Group('persistence')]
#[CoversClass(StoredChangeRequests::class)]
#[CoversClass(CycleTally::class)]
#[CoversClass(RedCiSentBack::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(VerdictForTheLoop::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(MarkVerdictsStaleHandler::class)]
#[UsesClass(MarkVerdictsStale::class)]
final class StoredChangeRequestsTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testARoundAskingForChangesOnTheHeadAsksForChanges(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

        self::assertTrue($this->requests()->areAskedOn('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    public function testARoundAskingOnlyForEvidenceTheOwnerProvidesSendsNothingBack(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, new Verdict(Decision::Changes, [$this->ownerEvidence()], [], []));

        self::assertFalse($this->requests()->areAskedOn('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    public function testARoundAskingForOwnerEvidenceBesideAFindingOfTheBuilderStillSendsTheHeadBack(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, new Verdict(Decision::Changes, [...$this->changes()->findings, $this->ownerEvidence()], [], []));

        self::assertTrue($this->requests()->areAskedOn('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    public function testARoundAskingForChangesWhosePublicationIsStillQueuedAsksForNothingYet(): void
    {
        $this->judgedUnpublishedAt(SampleIdentity::HEAD, $this->changes());

        self::assertFalse($this->requests()->areAskedOn('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    public function testAPublishedSendBackStillAsksWhileALaterApprovalOfTheHeadAwaitsPublication(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());
        $this->judgedUnpublishedAt(SampleIdentity::HEAD, new Verdict(Decision::Approve, [], [], []));

        self::assertTrue($this->requests()->areAskedOn('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    public function testAPublishedApprovalAfterAPublishedSendBackOfTheHeadAsksForNothing(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());
        $this->judgedAt(SampleIdentity::HEAD, new Verdict(Decision::Approve, [], [], []));

        self::assertFalse($this->requests()->areAskedOn('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    public function testAnApprovingRoundOnTheHeadAsksForNothing(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, new Verdict(Decision::Approve, [], [], []));

        self::assertFalse($this->requests()->areAskedOn('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    public function testARoundAskingForChangesOnAnOlderHeadAsksNothingOfTheCurrentHead(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

        self::assertFalse($this->requests()->areAskedOn('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::NEW_HEAD)));
    }

    public function testAHeadNoRoundJudgedAsksForNothing(): void
    {
        $this->fixture->startAtHead(RoundFixture::CHANGE, SampleIdentity::HEAD);

        self::assertFalse($this->requests()->areAskedOn('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    public function testARoundOfAnotherProjectAsksNothingOfThisProject(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

        self::assertFalse($this->requests()->areAskedOn('beta', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    // The second head repeats the first's open finding, which the ledger numbers F1, because a round that names no open finding gives the builder nothing to act on and counts as blocked.
    public function testPublishedSendBacksOnTwoHeadsCountAsTwoCycles(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());
        $this->judgedAt(SampleIdentity::NEW_HEAD, new Verdict(Decision::Changes, [new Finding('F1', Severity::P2, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Developer, true, null, null)], [], []));

        self::assertSame(2, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testAnOpenRoundCompletesNoCycle(): void
    {
        $this->fixture->startAtHead(RoundFixture::CHANGE, SampleIdentity::HEAD);

        self::assertSame(0, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testASendBackCountsOnlyOncePublished(): void
    {
        $this->judgedUnpublishedAt(SampleIdentity::HEAD, $this->changes());
        self::assertSame(0, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));

        $round = $this->fixture->transactions()->latestJudgedAt('alpha', RoundFixture::CHANGE, SampleIdentity::HEAD);
        self::assertInstanceOf(ReviewRound::class, $round);
        $this->fixture->transactions()->recordPublication($round, HeadStatus::Failure, OwnerFindings::None);

        self::assertSame(1, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedApprovalKeepsTheEarlierCycleCount(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());
        $this->judgedAt(SampleIdentity::NEW_HEAD, new Verdict(Decision::Approve, [], [], []));

        self::assertSame(1, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedWithdrawalWithoutACommentCompletesNoCycle(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, new Verdict(Decision::Approve, [], [], []));
        $round = $this->fixture->transactions()->latestJudgedAt('alpha', RoundFixture::CHANGE, SampleIdentity::HEAD);
        self::assertInstanceOf(ReviewRound::class, $round);
        $commands = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $commands);
        new MarkVerdictsStaleHandler($this->fixture->transactions(), $commands)(new MarkVerdictsStale($round->id()->toRfc4122()));

        self::assertSame(0, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testABlockedRoundCompletesNoCycle(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, new Verdict(Decision::Blocked, [], [], []));

        self::assertSame(0, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testASendBackOfAnotherProjectCompletesNoCycleHere(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

        self::assertSame(0, $this->requests()->completedCycles('beta', RoundFixture::CHANGE));
    }

    public function testTwoRedCiSendBacksInARowCompleteNoCycleAndTheThirdCompletesOne(): void
    {
        $this->sentBackForRedCi(RoundFixture::CHANGE, 2);
        self::assertSame(0, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));

        $this->sentBackForRedCi(RoundFixture::CHANGE, 1);

        self::assertSame(1, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testAfterTheThirdRedCiSendBackTheNextTwoAreFreeAgain(): void
    {
        $this->sentBackForRedCi(RoundFixture::CHANGE, 5);

        self::assertSame(1, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedRequestForChangesStartsAFreshAllowanceOfTwoFreeRedCiSendBacks(): void
    {
        $this->sentBackForRedCi(RoundFixture::CHANGE, 2, 0);
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());
        $this->sentBackForRedCi(RoundFixture::CHANGE, 2, 1);

        self::assertSame(1, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testTwoSendBacksBeforeAndOneAfterARequestForChangesInTheSameInstantCountOneCycle(): void
    {
        $this->sentBackForRedCi(RoundFixture::CHANGE, 2, 0);
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());
        $this->sentBackForRedCi(RoundFixture::CHANGE, 1, 1);

        self::assertSame(1, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testThreeSendBacksBeforeARequestForChangesInTheSameInstantCountTwoCycles(): void
    {
        $this->sentBackForRedCi(RoundFixture::CHANGE, 3, 0);
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

        self::assertSame(2, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testPublishedRequestsLeaveRedCiSendBacksOut(): void
    {
        $this->sentBackForRedCi(RoundFixture::CHANGE, 3, 0);
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

        self::assertSame(1, $this->requests()->publishedRequests('alpha', RoundFixture::CHANGE));
    }

    public function testARedCiRowThatDoesNotReadAsASendBackCompletesNoCycle(): void
    {
        foreach (['{"project":"alpha","change":"'.RoundFixture::CHANGE.'","head":"h","failed_jobs":"two","requests_before":0}', 'not json', '[]'] as $payload) {
            self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::RedCiSentBack, $payload, 'alpha'))->succeeded());
        }
        $this->sentBackForRedCi(RoundFixture::CHANGE, 2, 0);

        self::assertSame(0, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testRedCiSendBacksOfAnotherChangeOrProjectCompleteNoCycleHere(): void
    {
        $this->sentBackForRedCi('https://github.com/acme/widget/pull/99', 3);

        self::assertSame([0, 0], [$this->requests()->completedCycles('alpha', RoundFixture::CHANGE), $this->requests()->completedCycles('beta', 'https://github.com/acme/widget/pull/99')]);
    }

    public function testRedCiSendBacksOfHeadsBehindMainCompleteNoCycleHoweverMany(): void
    {
        $this->sentBackBehindMain(4);

        self::assertSame(0, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testASendBackBehindMainBetweenCountedOnesNeitherCountsNorStartsANewRow(): void
    {
        $this->sentBackForRedCi(RoundFixture::CHANGE, 1);
        $this->sentBackBehindMain(1);
        $this->sentBackForRedCi(RoundFixture::CHANGE, 1);
        self::assertSame(0, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));

        $this->sentBackForRedCi(RoundFixture::CHANGE, 1);
        self::assertSame(1, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    public function testRowsThatDoNotSayWhetherTheHeadContainedMainStillCount(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->recorded('{"project":"alpha","change":"'.RoundFixture::CHANGE.'","head":"'.SampleIdentity::HEAD.'","failed_jobs":2,"requests_before":0,"cause":"ci_failed"}');
        }

        self::assertSame(1, $this->requests()->completedCycles('alpha', RoundFixture::CHANGE));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    // Recorded as the review lane's SendBackRedCi records it, all in the instant the frozen clock holds, so only the published requests each row saw place it.
    private function sentBackForRedCi(string $change, int $times, int $requestsBefore = 0): void
    {
        foreach (range(1, $times) as $ignored) {
            $this->recorded(StoredSerializerFactory::create()->serialize(new RedCiSentBack('alpha', $change, SampleIdentity::HEAD, 2, $requestsBefore), JsonEncoder::FORMAT));
        }
    }

    private function sentBackBehindMain(int $times): void
    {
        foreach (range(1, $times) as $ignored) {
            $this->recorded(StoredSerializerFactory::create()->serialize(new RedCiSentBack('alpha', RoundFixture::CHANGE, SampleIdentity::HEAD, 2, 0, containedMain: false), JsonEncoder::FORMAT));
        }
    }

    private function recorded(string $payload): void
    {
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::RedCiSentBack, $payload, 'alpha'))->succeeded());
    }

    private function changes(): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('A', Severity::P2, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Developer, false, null, null)], [], []);
    }

    // Published as PublishVerdictHandler records a write the forge took, because only a published round asks for changes.
    private function judgedAt(string $head, Verdict $verdict): void
    {
        $this->judgedUnpublishedAt($head, $verdict);
        $round = $this->fixture->transactions()->latestJudgedAt('alpha', RoundFixture::CHANGE, $head);
        self::assertInstanceOf(ReviewRound::class, $round);
        $this->fixture->transactions()->recordPublication($round, Decision::Approve === $verdict->verdict ? HeadStatus::Success : HeadStatus::Failure, OwnerFindings::None);
    }

    private function judgedUnpublishedAt(string $head, Verdict $verdict): void
    {
        $vendor = new VerdictPerRole([], null, $verdict);
        // Only this round's messages and judgings, because a test may judge a second round of the head.
        $sentBefore = count($this->fixture->bus->messages);
        $judgedBefore = count($this->fixture->judgings());
        $this->fixture->startAtHead(RoundFixture::CHANGE, $head);
        foreach (array_slice($this->fixture->bus->messages, $sentBefore) as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach (array_slice($this->fixture->judgings(), $judgedBefore) as $judging) {
            $this->fixture->judge($vendor)($judging);
        }
    }

    private function requests(): StoredChangeRequests
    {
        $ledger = new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([]));

        return new StoredChangeRequests($this->fixture->transactions(), new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $this->fixture->findingStore(), $ledger, new ChangeDecision()), $this->fixture->ledger(), $this->fixture->ledgerPayloads(), $this->fixture->findingStore(), $ledger);
    }

    // As a reviewer writes it, routed to the owner by the reviewer step (OwnerEvidence), so the test goes through the same path a round takes.
    private function ownerEvidence(): Finding
    {
        return new Finding('B', Severity::P2, 'PR.md', 1, null, 'E2 is not proved.', FixableBy::Developer, false, Finding::NEEDS_THE_OWNER.' E2', null);
    }
}
