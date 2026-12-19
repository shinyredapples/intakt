<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\StoredHeadActList;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(StoredHeadActList::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(CommitId::class)]
final class StoredHeadActListTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testTheActListComesFromTheLatestJudgedRoundOfExactlyThatHead(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

        $list = $this->actList()->of('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD));

        self::assertSame(['Fix the guard.'], array_map(static fn (Finding $finding): string => $finding->text, $list));
    }

    public function testTheActListHoldsOnlyWhatTheBuilderCanActOnWithTheP1First(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, new Verdict(Decision::Changes, [
            new Finding('A', Severity::P2, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Developer, false, null, null),
            new Finding('B', Severity::P1, 'PR.md', 1, null, 'E2 is not proved.', FixableBy::Developer, false, Finding::NEEDS_THE_OWNER.' E2', null),
            new Finding('C', Severity::P1, 'src/Other.php', 40, null, 'Close the hole.', FixableBy::Developer, false, null, null),
        ], [], []));

        $list = $this->actList()->of('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD));

        self::assertSame(['Close the hole.', 'Fix the guard.'], array_map(static fn (Finding $finding): string => $finding->text, $list));
    }

    public function testARoundOfAnOlderHeadGivesTheCurrentHeadNoActList(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

        self::assertSame([], $this->actList()->of('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::NEW_HEAD)));
    }

    public function testAHeadNoRoundJudgedHasNoActList(): void
    {
        $this->fixture->startAtHead(RoundFixture::CHANGE, SampleIdentity::HEAD);

        self::assertSame([], $this->actList()->of('alpha', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
    }

    public function testARoundOfAnotherProjectGivesThisProjectNoActList(): void
    {
        $this->judgedAt(SampleIdentity::HEAD, $this->changes());

        self::assertSame([], $this->actList()->of('beta', RoundFixture::CHANGE, new CommitId(SampleIdentity::HEAD)));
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

    private function actList(): StoredHeadActList
    {
        $ledger = new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([]));

        return new StoredHeadActList($this->fixture->transactions(), $this->fixture->findingStore(), $ledger);
    }
}
