<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(StoredChangeRequests::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(VerdictForTheLoop::class)]
#[UsesClass(CommitId::class)]
final class StoredChangeRequestsTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testARoundAskingForChangesOnTheHeadAsksForChanges(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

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

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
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
        $this->fixture->transactions()->recordPublication($round);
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

        return new StoredChangeRequests($this->fixture->transactions(), new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $this->fixture->findingStore(), $ledger, new ChangeDecision()));
    }
}
