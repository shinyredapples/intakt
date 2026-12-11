<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundOpening;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\FirstStatementOfATransaction;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;

// Two processes on one database file, as two workers of an install, because the lock holder must commit independently while the opener is blocked; the recorder holds the write lock from before the opener starts until the opener has had time to fail.
#[CoversClass(ReviewRounds::class)]
#[UsesClass(RoundOpening::class)]
#[UsesClass(StoredFindings::class)]
final class RoundOpeningOnSqliteTest extends KernelTestCase
{
    private const string OPENED = 'feat/opened';
    private const string RECORDER_HOLDS_THE_LOCK = 'recorder-holds-the-lock';
    private const string OPENING = 'opening';

    private RoundFixture $fixture;

    /**
     * @return iterable<string, array{int}>
     */
    public static function earlierRoundsOfTheOpenedPullRequest(): iterable
    {
        yield 'its first round' => [0];
        yield 'its next round' => [1];
    }

    #[DataProvider('earlierRoundsOfTheOpenedPullRequest')]
    public function testARoundOpensWhileAnotherPullRequestRecordsItsVerdicts(int $earlierRounds): void
    {
        $recorded = $this->fixture->start(1);
        $message = $this->fixture->bus->messages[0];

        for ($round = 0; $round < $earlierRounds; ++$round) {
            $this->fixture->startFor(self::OPENED, $this->fixture->bus, 1);
        }

        $opener = SecondProcess::forked(function (SecondProcess $opener): string {
            $opener->waitFor(self::RECORDER_HOLDS_THE_LOCK);
            $firstStatement = new FirstStatementOfATransaction(static fn () => $opener->mark(self::OPENING));
            $entities = $this->entitiesOfAnotherWorker($firstStatement);
            $round = $this->fixture->startByAnotherWorker($entities, self::OPENED);

            return $round.'|'.$firstStatement->first();
        });
        $holdTheLock = static function () use ($opener): void {
            $opener->mark(self::RECORDER_HOLDS_THE_LOCK);
            $opener->waitFor(self::OPENING);
            $opener->waitForItsEndAtMost(0.5);
        };

        try {
            $this->fixture->worker($this->entitiesOfAnotherWorker(new AfterTheChangeIsLocked($holdTheLock)), new VerdictPerRole(), new InMemoryLedger())($message);
        } catch (Throwable $failure) {
            $opener->abandon();

            throw $failure;
        }

        [$opened, $firstStatement] = [...explode('|', $opener->outcome(), 2), ''];

        self::assertTrue(Uuid::isValid($opened), $opened.' '.$firstStatement);
        self::assertStringStartsWith('UPDATE change_findings SET rounds = rounds WHERE 1 = 0', $firstStatement);
        self::assertSame([RoundState::Complete, $earlierRounds + 1], [$this->fixture->round($recorded->id()->toRfc4122())->state(), $this->fixture->round($opened)->number()]);
    }

    public function testAnExistingRollbackJournalDatabaseOpensTheNextRoundAfterReconnecting(): void
    {
        $this->fixture->start(1);
        $connection = $this->fixture->entities->getConnection();
        $connection->close();

        $next = $this->fixture->round($this->fixture->startOn($this->fixture->bus, 1));

        self::assertSame([2, 'delete'], [$next->number(), $connection->fetchOne('PRAGMA journal_mode')]);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $connection = $this->fixture->entities->getConnection();

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite takes one write lock for the whole database.');
        }

        // Rollback journal mode, because a new database file starts in it and the install that failed ran in it.
        self::assertSame('delete', $connection->fetchOne('PRAGMA journal_mode=DELETE'));
    }

    private function entitiesOfAnotherWorker(?LoggerInterface $statements): EntityManager
    {
        $configuration = new Configuration();

        if ($statements instanceof LoggerInterface) {
            $configuration->setMiddlewares([new Middleware($statements)]);
        }

        return new EntityManager(DriverManager::getConnection($this->fixture->entities->getConnection()->getParams(), $configuration), $this->fixture->entities->getConfiguration());
    }
}
