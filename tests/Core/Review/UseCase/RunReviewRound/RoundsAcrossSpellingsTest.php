<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(StoredFindings::class)]
#[CoversClass(ReviewRounds::class)]
#[UsesClass(ChangeAddress::class)]
final class RoundsAcrossSpellingsTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string OTHER_SPELLING = 'https://github.com/Acme/Widgets/pull/7';

    public function testTwoSpellingsOfOnePullRequestNumberTheirRoundsOneAndTwo(): void
    {
        $fixture = new RoundFixture(self::getContainer());

        $first = $fixture->round($fixture->startAtHead(self::PULL, SampleIdentity::HEAD));
        $second = $fixture->round($fixture->startAtHead(self::OTHER_SPELLING, SampleIdentity::HEAD));

        self::assertSame([1, 2], [$first->number(), $second->number()]);
    }

    public function testARoundIsStoredUnderTheCanonicalAddressWhateverSpellingNamedIt(): void
    {
        $fixture = new RoundFixture(self::getContainer());

        $round = $fixture->round($fixture->startAtHead(self::OTHER_SPELLING, SampleIdentity::HEAD));

        self::assertSame(self::PULL, $round->change());
    }

    public function testALaterJudgedRoundOfTheSameHeadUnderAnotherSpellingSupersedesTheEarlierOne(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $earlier = $this->judgedRound($fixture, self::PULL);
        $this->judgedRound($fixture, self::OTHER_SPELLING);

        self::assertTrue($fixture->transactions()->judgedAfter($fixture->round($earlier)));
    }

    public function testARoundLeftUnderAnOldSpellingLocksTheCanonicalSequenceAfterItsOwn(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $old = $fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $fixture->moveToOldSpelling(self::PULL, self::OTHER_SPELLING);
        $canonical = $fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        self::assertSame([self::OTHER_SPELLING, self::PULL], $this->changesLockedBy($fixture, $old));
        self::assertSame([self::PULL], $this->changesLockedBy($fixture, $canonical));
    }

    public function testRoundsLeftUnderTwoOldSpellingsLockOneCanonicalRow(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $first = $fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $fixture->moveToOldSpelling(self::PULL, self::OTHER_SPELLING);
        $second = $fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $fixture->moveToOldSpelling(self::PULL, self::PULL.'#x');
        $this->changesLockedBy($fixture, $first);

        self::assertSame([self::PULL.'#x', self::PULL], $this->changesLockedBy($fixture, $second));
        self::assertSame([self::PULL], $fixture->entities->getConnection()->fetchFirstColumn('SELECT change_ref FROM change_findings WHERE change_ref = ?', [self::PULL]));
    }

    public function testADatabaseThatAbortsTheTransactionWhileTheCanonicalRowIsCreatedLeavesNoTransactionOpen(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $connection = $fixture->entities->getConnection();

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The trigger that ends the whole transaction, as an InnoDB deadlock does, is written for SQLite.');
        }

        $round = $fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $fixture->moveToOldSpelling(self::PULL, self::OTHER_SPELLING);
        $connection->executeStatement("CREATE TEMP TRIGGER abort_findings_insert BEFORE INSERT ON change_findings BEGIN SELECT RAISE(ROLLBACK, 'transaction aborted by the database'); END");

        try {
            $fixture->transactions()->withLockedRoundAndChange(Uuid::fromString($round), static function (): void {
            });
            self::fail('The insert of the canonical row should end the transaction.');
        } catch (Exception) {
            self::assertFalse($connection->isTransactionActive());
        } finally {
            $connection->executeStatement('DROP TRIGGER IF EXISTS abort_findings_insert');
        }
    }

    public function testTheRoundsOfAChangeAreOneSequenceAcrossSpellings(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $first = $fixture->startAtHead(self::OTHER_SPELLING, SampleIdentity::HEAD);
        $second = $fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        $rounds = $fixture->transactions()->ofChange($fixture->round($first));

        self::assertSame([$first, $second], array_map(static fn (ReviewRound $round): string => $round->id()->toRfc4122(), $rounds));
    }

    public function testTwoSpellingsOfOnePullRequestWithAFragmentNumberTheirRoundsOneAndTwo(): void
    {
        $fixture = new RoundFixture(self::getContainer());

        $first = $fixture->round($fixture->startAtHead(self::OTHER_SPELLING.'#discussion', SampleIdentity::HEAD));
        $second = $fixture->round($fixture->startAtHead(self::PULL.'#discussion', SampleIdentity::HEAD));

        self::assertSame([1, 2, self::PULL], [$first->number(), $second->number(), $second->change()]);
    }

    public function testTwoLocalBranchesWhoseNamesDifferOnlyInLetterCaseNumberTheirRoundsApart(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('MySQL and MariaDB compare the address without letter case, so two branch names that differ only in letter case share one row there.');
        }

        $upper = $fixture->round($fixture->startAtHead('feat/Widget', SampleIdentity::HEAD));
        $lower = $fixture->round($fixture->startAtHead('feat/widget', SampleIdentity::HEAD));

        self::assertSame(['feat/Widget', 1, 1], [$upper->change(), $upper->number(), $lower->number()]);
    }

    private function judgedRound(RoundFixture $fixture, string $address): string
    {
        $sent = count($fixture->bus->messages);
        $judged = count($fixture->judgings());
        $round = $fixture->startAtHead($address, SampleIdentity::HEAD);
        $vendor = new VerdictPerRole([]);

        foreach (array_slice($fixture->bus->messages, $sent) as $message) {
            $fixture->deliver($message, $vendor);
        }

        foreach (array_slice($fixture->judgings(), $judged) as $judging) {
            $fixture->judge($vendor)($judging);
        }

        return $round;
    }

    /**
     * @return list<mixed>
     */
    private function changesLockedBy(RoundFixture $fixture, string $round): array
    {
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $queries->reset();
        $fixture->transactions()->withLockedRoundAndChange(Uuid::fromString($round), static function (): void {
        });
        $ran = array_merge(...array_values($queries->getData()));
        $bound = array_column($ran, 'params');
        $locked = [];

        // Only statements that name a change, because on SQLite the transaction first takes the write lock with an empty write that names none.
        foreach (array_column($ran, 'sql') as $index => $sql) {
            if (is_string($sql) && 1 === preg_match('/^(UPDATE|SELECT 1 FROM) change_findings/', $sql) && is_array($bound[$index]) && [] !== $bound[$index]) {
                $locked[] = $bound[$index][1] ?? null;
            }
        }

        return $locked;
    }
}
