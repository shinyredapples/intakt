<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsk;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(StoredLatestRoundStatus::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(ReviewStatus::class)]
#[UsesClass(VerdictForTheLoop::class)]
#[UsesClass(OwnerAsks::class)]
final class StoredLatestRoundStatusTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testAChangeNoRoundReviewedHasNoStatus(): void
    {
        self::assertNull($this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAQueuedRoundIsInReview(): void
    {
        $this->fixture->startFor(RoundFixture::CHANGE, $this->fixture->bus, 2);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAJudgedRoundWhosePublicationHasNotRunStaysInReview(): void
    {
        $this->judgedRound();

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedApprovalWaitsForCiOrTheMerge(): void
    {
        $this->publishedRound(HeadStatus::Success);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedRequestForChangesWaitsForTheBuilder(): void
    {
        $this->publishedRound(HeadStatus::Failure);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAnApprovalPublishedAsAnOwnerAskIsWaitingOnYou(): void
    {
        $this->publishedRound(HeadStatus::Pending);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testARequestForChangesPublishedBeforeItsStatusWasKeptWaitsForTheBuilder(): void
    {
        $this->publishedRound(HeadStatus::Failure, ['Look at part 1.' => new Verdict(Decision::Changes, [$this->p1()], [], [])]);
        $this->forgetThePublishedStatus();

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAnApprovalPublishedBeforeItsStatusWasKeptWaitsForCiOrTheMerge(): void
    {
        $this->publishedRound(HeadStatus::Success);
        $this->forgetThePublishedStatus();

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAnOwnerAskPublishedBeforeItsStatusWasKeptIsWaitingOnYou(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Pending);
        $round = $this->fixture->transactions()->stored($roundId);
        $head = $round->identity()->commits->head;
        $ask = new OwnerAsk(ProtectedChanges::touching(new Paths('bin/check')), new PublishedVerdict($head, HeadStatus::Pending, 'Intakt approves this head; it touches protected paths and waits for the owner.', 'Approved.', new ReviewToken($roundId)));
        new OwnerAsks(new HandedOverChanges($this->fixture->ledger()), self::createStub(ProtectedHeads::class), $this->fixture->ledger())->record($round, $ask);
        $this->forgetThePublishedStatus();

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAStatusDecidedForARoundPublishedBeforeItWasKeptIsKeptSoTheNextReadStaysNarrow(): void
    {
        $this->publishedRound(HeadStatus::Failure, ['Look at part 1.' => new Verdict(Decision::Changes, [$this->p1()], [], [])]);
        $this->forgetThePublishedStatus();
        $this->latestStatus()->of('alpha', RoundFixture::CHANGE);
        $queries = $this->resetQueries();

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
        self::assertCount(1, $this->roundReadsIn($queries));
        self::assertSame(HeadStatus::Failure, $this->fixture->transactions()->latestPublicationOf('alpha', RoundFixture::CHANGE)['published'] ?? null);
    }

    public function testTheStatusOfARoundPublishedBeforeItWasKeptIsKeptOnThatRoundEvenWhenANewerRoundOpenedMeanwhile(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Failure);
        $this->forgetThePublishedStatus();
        $rounds = $this->fixture->transactions();
        $selected = $rounds->latestPublicationOf('alpha', RoundFixture::CHANGE);
        self::assertNotNull($selected);

        $newer = $this->fixture->startFor(RoundFixture::CHANGE, $this->fixture->bus, 2);

        self::assertSame($roundId, $rounds->refreshed($selected['id'])?->id()->toRfc4122());
        self::assertSame(HeadStatus::Failure, $rounds->keepPublishedStatus($selected['id'], HeadStatus::Failure));
        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
        self::assertNull($rounds->keepPublishedStatus(Uuid::fromString($newer), HeadStatus::Success));
    }

    public function testAStatusAnotherWorkerKeptFirstIsTheOneTheRoundHolds(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Success);

        self::assertSame(HeadStatus::Success, $this->fixture->transactions()->keepPublishedStatus(Uuid::fromString($roundId), HeadStatus::Failure));
    }

    public function testAPublicationAnotherWorkerRecordsAfterThisReaderReadTheRoundIsSeen(): void
    {
        $roundId = $this->judgedRound();
        $status = $this->latestStatus();
        self::assertSame(ReviewStatus::InReview, $status->of('alpha', RoundFixture::CHANGE));

        $writer = $this->fixture->anotherWorkersRounds();
        $writer->recordPublication($writer->stored($roundId), HeadStatus::Failure);

        self::assertSame(ReviewStatus::WithBuilder, $status->of('alpha', RoundFixture::CHANGE));
    }

    public function testTheStatusReadSelectsNoDiff(): void
    {
        $this->publishedRound(HeadStatus::Success);
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $queries->reset();

        $this->latestStatus()->of('alpha', RoundFixture::CHANGE);

        $reads = array_filter(
            array_map(static fn (array $query): string => is_string($query['sql']) ? $query['sql'] : '', array_merge(...array_values($queries->getData()))),
            static fn (string $sql): bool => str_contains($sql, 'FROM review_round'),
        );
        self::assertCount(1, $reads);
        self::assertDoesNotMatchRegularExpression('/\.diff\b/', implode("\n", $reads));
    }

    public function testANewRoundAfterAPublishedVerdictIsInReviewAgain(): void
    {
        $this->publishedRound(HeadStatus::Success);

        $this->fixture->startFor(RoundFixture::CHANGE, $this->fixture->bus, 2);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedVerdictOfAnotherProjectLeavesTheChangeWithoutStatus(): void
    {
        $this->publishedRound(HeadStatus::Success);

        self::assertNull($this->latestStatus()->of('beta', RoundFixture::CHANGE));
    }

    public function testTheStatusReadOfAChangeWithoutRoundsReadsNoAddressOfTheProjectsOtherPullRequests(): void
    {
        $this->roundOf('https://github.com/acme/widgets/pull/5');
        $this->roundOf('feat/other');
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $queries->reset();

        self::assertNull($this->latestStatus()->of('alpha', 'https://github.com/acme/widgets/pull/9'));
        self::assertNull($this->latestStatus()->of('alpha', 'feat/none'));

        $reads = array_filter(
            array_map(static fn (array $query): string => is_string($query['sql']) ? $query['sql'] : '', array_merge(...array_values($queries->getData()))),
            static fn (string $sql): bool => str_contains($sql, 'FROM review_round'),
        );
        self::assertNotSame([], $reads);
        foreach ($reads as $sql) {
            self::assertMatchesRegularExpression('/change_ref\s+=\s|INSTR\(\w+\.change_ref, \?\)|LOCATE\(\?, \w+\.change_ref\)|POSITION\(\? IN \w+\.change_ref\)/i', $sql);
        }
    }

    public function testARoundOfPullRequest123GivesNoStatusToPullRequest12(): void
    {
        $this->roundOf('https://github.com/acme/widgets/pull/123');

        self::assertNull($this->latestStatus()->of('alpha', 'https://github.com/acme/widgets/pull/12'));
        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', 'https://github.com/acme/widgets/pull/123'));
    }

    public function testAPullRequestNamedWithAnotherSpellingFindsItsRound(): void
    {
        $this->roundOf('https://github.com/acme/widgets/pull/7');

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', 'https://GitHub.com/Acme/Widgets/pull/7/'));
    }

    public function testALocalBranchMatchesOnlyItsExactStoredSpelling(): void
    {
        $this->roundOf('feat/thing');

        self::assertNull($this->latestStatus()->of('alpha', 'FEAT/thing'));
        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', 'feat/thing'));
    }

    public function testASpellingWithALeadingNullByteStillFindsItsRound(): void
    {
        $canonical = 'https://github.com/acme/widgets/pull/12';
        $this->roundOf($canonical);
        $entities = self::getContainer()->get(EntityManagerInterface::class);
        if ($entities->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('PostgreSQL cannot store a NUL byte in a text column.');
        }
        $entities->getConnection()->executeStatement('UPDATE review_round SET change_ref = ?', ["\0".$canonical]);
        $entities->clear();

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', $canonical));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function latestStatus(): StoredLatestRoundStatus
    {
        return $this->fixture->latestStatus();
    }

    private function roundOf(string $change): void
    {
        $this->fixture->startFor($change, $this->fixture->bus, 2);
    }

    private function p1(): Finding
    {
        return new Finding('F1', Severity::P1, 'src/Thing.php', 3, null, 'The thing breaks on an empty list.', FixableBy::Builder, false, null, null);
    }

    private function resetQueries(): DebugDataHolder
    {
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $queries->reset();

        return $queries;
    }

    /**
     * @return list<string>
     */
    private function roundReadsIn(DebugDataHolder $queries): array
    {
        $logged = array_merge(...array_values(array_filter($queries->getData(), is_array(...))));
        $reads = [];

        foreach (array_map(static fn (mixed $query): mixed => is_array($query) ? $query['sql'] ?? null : null, $logged) as $sql) {
            if (is_string($sql) && str_contains($sql, 'review_round')) {
                $reads[] = $sql;
            }
        }

        return $reads;
    }

    // Cleared in the database, because a round published before migration Version20261212110000 kept only the time of its publication.
    private function forgetThePublishedStatus(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_status = NULL');
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function publishedRound(HeadStatus $status, array $verdicts = []): string
    {
        $roundId = $this->judgedRound($verdicts);
        $rounds = $this->fixture->transactions();

        $rounds->recordPublication($rounds->stored($roundId), $status);

        return $roundId;
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function judgedRound(array $verdicts = []): string
    {
        $vendor = new VerdictPerRole($verdicts);
        $sent = count($this->fixture->bus->messages);
        $judged = count($this->fixture->judgings());
        $roundId = $this->fixture->startFor(RoundFixture::CHANGE, $this->fixture->bus, 2);
        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach (array_slice($this->fixture->judgings(), $judged) as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $roundId;
    }
}
