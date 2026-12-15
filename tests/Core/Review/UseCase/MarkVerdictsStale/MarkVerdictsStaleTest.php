<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\MarkVerdictsStale;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\IdentityField;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\RoundVerdicts;
use Intakt\Core\Review\Contract\Standing;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Contract\VerdictsOfRound;
use Intakt\Core\Review\Contract\VerdictStanding;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\HolderReReviews;
use Intakt\Core\Review\UseCase\MarkVerdictsStale\MarkVerdictsStaleHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\ReadVerdicts\RoundNotFound;
use Intakt\Core\Review\UseCase\ReadVerdicts\VerdictsOfRoundHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\HeadMove;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;

#[Group('persistence')]
#[CoversClass(MarkVerdictsStaleHandler::class)]
#[CoversClass(MarkVerdictsStale::class)]
#[CoversClass(ReviewRound::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(RoundNotFound::class)]
#[UsesClass(VerdictsOfRoundHandler::class)]
#[UsesClass(VerdictsOfRound::class)]
#[UsesClass(RoundVerdicts::class)]
#[UsesClass(VerdictIdentity::class)]
#[UsesClass(VerdictStanding::class)]
#[UsesClass(HeadMove::class)]
#[UsesClass(PublishVerdict::class)]
#[UsesClass(HolderReReviews::class)]
final class MarkVerdictsStaleTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testARoundMarkedStaleHasStaleVerdictsEvenOnItsUnchangedIdentity(): void
    {
        $round = $this->fixture->start(2)->id()->toRfc4122();

        $this->handler()(new MarkVerdictsStale($round));

        $verdicts = $this->verdictsAtTheSameHead($round);
        self::assertSame(Standing::Stale, $verdicts->standing->standing);
        self::assertSame([IdentityField::Head], $verdicts->standing->changed);
        self::assertSame([], $verdicts->counting);
    }

    public function testMarkingOneRoundStaleLeavesTheVerdictsOfAnotherRoundCurrent(): void
    {
        $marked = $this->fixture->start(2)->id()->toRfc4122();
        $other = $this->fixture->startFor('8', $this->fixture->bus, 2);

        $this->handler()(new MarkVerdictsStale($marked));

        self::assertSame(Standing::Current, $this->verdictsAtTheSameHead($other)->standing->standing);
    }

    public function testALaterRoundOfTheChangeOnTheSameHeadIsWithdrawnWithTheMarkedRound(): void
    {
        $first = $this->fixture->startAtHead('7', str_repeat('a', 40));
        $again = $this->fixture->startAtHead('7', str_repeat('a', 40));
        $moved = $this->fixture->startAtHead('7', str_repeat('b', 40));
        $commands = new QueuedPublications();

        new MarkVerdictsStaleHandler($this->fixture->transactions(), $commands)(new MarkVerdictsStale($first));

        self::assertSame([true, true, false], array_map(fn (string $round): bool => $this->fixture->round($round)->hasStaleVerdicts(), [$first, $again, $moved]));
        self::assertEquals([new PublishVerdict($first), new PublishVerdict($again)], $commands->messages);
    }

    public function testACancelledCiRunIsKeptAsTheCauseOfTheMarkedRoundAndOfItsLaterRoundOnTheSameHead(): void
    {
        $first = $this->fixture->startAtHead('7', str_repeat('a', 40));
        $again = $this->fixture->startAtHead('7', str_repeat('a', 40));

        $this->handler()(new MarkVerdictsStale($first, WithdrawalCause::CiCancelled));

        self::assertSame([WithdrawalCause::CiCancelled, WithdrawalCause::CiCancelled], array_map(fn (string $round): WithdrawalCause => $this->fixture->round($round)->staleCause(), [$first, $again]));
    }

    public function testALaterMarkForAnotherCauseKeepsTheCauseOfTheFirstMark(): void
    {
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $this->handler()(new MarkVerdictsStale($round, WithdrawalCause::CiCancelled));

        $this->handler()(new MarkVerdictsStale($round));

        self::assertSame(WithdrawalCause::CiCancelled, $this->fixture->round($round)->staleCause());
    }

    // Written in the database, because migration Version20261215161000 leaves a round marked before it stale without a cause, which no code path stores any more.
    public function testARoundMarkedBeforeCausesWereKeptKeepsItsFailedCheckWhenACancellationMarksItAgain(): void
    {
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $this->fixture->entities->getConnection()->executeStatement('UPDATE review_round SET verdicts_stale = ?, stale_cause = NULL', [true], [ParameterType::BOOLEAN]);
        $this->fixture->entities->clear();

        $this->handler()(new MarkVerdictsStale($round, WithdrawalCause::CiCancelled));

        self::assertSame(WithdrawalCause::FailedCheck, $this->fixture->round($round)->staleCause());
    }

    // Moved to another spelling in the database, because migration Version20261122100000 left an older install's round like that, while every later round is stored canonically.
    public function testALaterCanonicalRoundOnTheHeadIsWithdrawnWithARoundLeftUnderAnOldSpelling(): void
    {
        if ($this->fixture->entities->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('MySQL and MariaDB compare the address without letter case, so an old spelling that differs only in letter case shares the row of the canonical one there.');
        }

        $canonical = 'https://github.com/acme/widgets/pull/7';
        $legacy = $this->fixture->startAtHead($canonical, str_repeat('a', 40));
        $this->fixture->entities->getConnection()->executeStatement('UPDATE review_round SET change_ref = ? WHERE change_ref = ?', ['https://github.com/Acme/Widgets/pull/7', $canonical]);
        $this->fixture->entities->clear();
        $later = $this->fixture->startAtHead($canonical, str_repeat('a', 40));
        $moved = $this->fixture->startAtHead($canonical, str_repeat('b', 40));

        new MarkVerdictsStaleHandler($this->fixture->transactions(), new QueuedPublications())(new MarkVerdictsStale($legacy));

        self::assertSame([true, true, false], array_map(fn (string $round): bool => $this->fixture->round($round)->hasStaleVerdicts(), [$legacy, $later, $moved]));
    }

    public function testARoundUnderAnOldSpellingInTheCanonicalSequenceWithdrawsOnlyTheLaterRoundsOnTheHeadOnce(): void
    {
        $this->compareAddressesWithoutLetterCase();
        $canonical = 'https://github.com/acme/widgets/pull/7';
        [$earlier, $legacy, $later] = array_map(fn (string $head): string => $this->fixture->startAtHead($canonical, $head), array_fill(0, 3, str_repeat('a', 40)));
        $this->fixture->entities->getConnection()->executeStatement('UPDATE review_round SET change_ref = ? WHERE round_number = 2', ['https://github.com/Acme/widgets/pull/7']);
        $this->fixture->entities->clear();
        $commands = new QueuedPublications();

        new MarkVerdictsStaleHandler($this->fixture->transactions(), $commands)(new MarkVerdictsStale($legacy));

        self::assertSame([false, true, true], array_map(fn (string $round): bool => $this->fixture->round($round)->hasStaleVerdicts(), [$earlier, $legacy, $later]));
        self::assertEquals([new PublishVerdict($legacy), new PublishVerdict($later)], $commands->messages);
    }

    public function testTheWithdrawalOfARoundUnderAnOldSpellingInTheCanonicalSequenceIsPublishedUnlessALaterRoundOnTheHeadWasJudged(): void
    {
        $this->compareAddressesWithoutLetterCase();
        $canonical = 'https://github.com/acme/widgets/pull/7';
        [, $legacy] = array_map(fn (string $head): string => $this->fixture->startAtHead($canonical, $head), [str_repeat('a', 40), str_repeat('a', 40), str_repeat('b', 40)]);
        $connection = $this->fixture->entities->getConnection();
        $connection->executeStatement('UPDATE review_round SET change_ref = ? WHERE round_number = 2', ['https://github.com/Acme/widgets/pull/7']);
        $connection->executeStatement("UPDATE review_round SET state = 'judged'");
        $this->fixture->entities->clear();
        $commands = new QueuedPublications();
        $rounds = $this->fixture->transactions();

        new MarkVerdictsStaleHandler($rounds, $commands)(new MarkVerdictsStale($legacy));

        self::assertEquals([new PublishVerdict($legacy)], $commands->messages);
        self::assertFalse($rounds->judgedAfter($this->fixture->round($legacy)), 'The publication drops the withdrawal as superseded.');

        $this->fixture->startAtHead($canonical, str_repeat('a', 40));
        self::assertFalse($rounds->judgedAfter($this->fixture->round($legacy)), 'A round that is not judged yet superseded the round.');
        $connection->executeStatement("UPDATE review_round SET state = 'judged'");
        self::assertTrue($rounds->judgedAfter($this->fixture->round($legacy)));
    }

    public function testAPublicationThatFailsLeavesNoLaterRoundOnTheHeadCurrent(): void
    {
        $original = $this->fixture->startAtHead('7', str_repeat('a', 40));
        $later = $this->fixture->startAtHead('7', str_repeat('a', 40));

        try {
            new MarkVerdictsStaleHandler($this->fixture->transactions(), new FailingPublications())(new MarkVerdictsStale($original));
            self::fail('The publication did not fail.');
        } catch (RuntimeException) {
        }

        self::assertSame([true, true], array_map(fn (string $round): bool => $this->fixture->round($round)->hasStaleVerdicts(), [$original, $later]));
    }

    public function testAnUnknownRoundCannotBeMarkedStale(): void
    {
        $this->expectException(RoundNotFound::class);

        $this->handler()(new MarkVerdictsStale('not-a-round'));
    }

    public function testMarkingARoundStaleQueuesItsPublicationAgainSoAnApprovalAlreadyOnTheForgeIsWithdrawn(): void
    {
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $commands = new QueuedPublications();

        new MarkVerdictsStaleHandler($this->fixture->transactions(), $commands)(new MarkVerdictsStale($round));

        self::assertEquals([new PublishVerdict($round)], $commands->messages);
    }

    public function testAReReviewOpenedWhileTheWithdrawalReadsTheChangesRoundsIsWithdrawnToo(): void
    {
        $this->fixture->startAtHead('7', str_repeat('b', 40));
        $original = $this->fixture->startFromRepositoryAtHead('7', str_repeat('a', 40));
        $openings = new ReReviewOpenings($this->fixture);
        $holder = new HolderReReviews($this->fixture->transactions(), $this->fixture->ledger(), $this->fixture->ledgerPayloads(), $openings);
        $withdrawing = new EntityManager(DriverManager::getConnection($this->fixture->entities->getConnection()->getParams()), $this->fixture->entities->getConfiguration());
        $withdrawing->getEventManager()->addEventListener([Events::postLoad], new OpenOnTheFirstOtherRound($original, static fn () => $holder->startAfterRejectionIn($original)));

        new MarkVerdictsStaleHandler($this->fixture->transactionsOn($withdrawing), $openings)(new MarkVerdictsStale($original));

        self::assertTrue($this->fixture->round($original)->hasStaleVerdicts());
        self::assertTrue(null === $openings->opened ? [] !== $openings->withdrawals : $this->fixture->round($openings->opened)->hasStaleVerdicts(), 'The re-review opened during the withdrawal kept a current approval.');
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    // MySQL and MariaDB compare the address so by themselves; the next test's reset rebuilds the altered SQLite table.
    private function compareAddressesWithoutLetterCase(): void
    {
        $connection = $this->fixture->entities->getConnection();

        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('PostgreSQL compares the address with its letter case.');
        }

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return;
        }

        /** @var list<string> $definitions */
        $definitions = $connection->fetchFirstColumn("SELECT sql FROM sqlite_schema WHERE tbl_name = 'review_round' AND sql IS NOT NULL ORDER BY type DESC");
        $connection->executeStatement('DROP TABLE review_round');

        foreach ($definitions as $definition) {
            $connection->executeStatement(preg_replace('/\bchange_ref VARCHAR\(\d+\)/', '$0 COLLATE NOCASE', $definition) ?? $definition);
        }
    }

    private function handler(): MarkVerdictsStaleHandler
    {
        return new MarkVerdictsStaleHandler($this->fixture->transactions(), new QueuedPublications());
    }

    private function verdictsAtTheSameHead(string $round): RoundVerdicts
    {
        return $this->fixture->verdictsOf(new VerdictsOfRound($round, $this->fixture->identityAt(SampleIdentity::HEAD, 2), new HeadMove(HeadMoveKind::Unmoved, new Paths())));
    }
}
