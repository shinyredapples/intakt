<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Intakt\Core\HandBack\Contract\PassedGates;
use Intakt\Core\HandBack\Domain\CheckResultRecord;
use Intakt\Core\HandBack\Infrastructure\StoredCheckResults;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;

#[Group('persistence')]
#[CoversClass(StoredCheckResults::class)]
#[CoversClass(HeadCheckResult::class)]
#[CoversClass(PassedGates::class)]
#[UsesClass(CheckResultRecord::class)]
final class StoredCheckResultsTest extends KernelTestCase
{
    private const string HEAD = '3f9c0a1b2d4e5f603f9c0a1b2d4e5f603f9c0a1b';

    private const string OTHER_HEAD = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    public function testARecordedResultIsReadBackForItsHead(): void
    {
        $result = new HeadCheckResult(CheckVerdict::Failed, 81234, new PassedGates('cs', 'phpstan'), 4211);

        $this->results()->record(self::HEAD, $result);

        self::assertEquals($result, $this->results()->ofHead(self::HEAD));
    }

    public function testAResultWithoutAReadableLineIsReadBackWithVerdictAndDurationOnly(): void
    {
        $this->results()->record(self::HEAD, new HeadCheckResult(CheckVerdict::TimedOut, 1800000, null, null));

        self::assertEquals(new HeadCheckResult(CheckVerdict::TimedOut, 1800000, null, null), $this->results()->ofHead(self::HEAD));
    }

    public function testAReadForAnotherHeadReturnsNone(): void
    {
        $this->results()->record(self::HEAD, new HeadCheckResult(CheckVerdict::Passed, 5000, new PassedGates('cs'), null));

        self::assertNull($this->results()->ofHead(self::OTHER_HEAD));
    }

    public function testASecondResultForTheSameHeadReplacesTheFirst(): void
    {
        $this->results()->record(self::HEAD, new HeadCheckResult(CheckVerdict::Failed, 5000, new PassedGates('cs'), null));

        $this->results()->record(self::HEAD, new HeadCheckResult(CheckVerdict::Passed, 6000, new PassedGates('cs', 'docs'), 12));

        self::assertEquals(new HeadCheckResult(CheckVerdict::Passed, 6000, new PassedGates('cs', 'docs'), 12), $this->results()->ofHead(self::HEAD));
    }

    public function testAnEmptyListOfPassedGatesStaysApartFromAnUnreadableLine(): void
    {
        $this->results()->record(self::HEAD, new HeadCheckResult(CheckVerdict::Failed, 5000, new PassedGates(), null));

        self::assertSame([], $this->gates($this->results()->ofHead(self::HEAD)?->passedGates));
    }

    public function testARowWithAVerdictIntaktDoesNotKnowReadsAsNone(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $connection->insert('handback_check_result', ['head' => self::HEAD, 'verdict' => 'green', 'duration_ms' => 5000]);

        self::assertNull($this->results()->ofHead(self::HEAD));
    }

    public function testARecordTheDatabaseRefusesIsLoggedAndNotThrown(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('The check result of a head was not recorded.');

        $this->withoutTable($logger)->record(self::HEAD, new HeadCheckResult(CheckVerdict::Passed, 5000, null, null));
    }

    public function testAReadTheDatabaseRefusesReturnsNone(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('The check result of a head could not be read.');

        self::assertNull($this->withoutTable($logger)->ofHead(self::HEAD));
    }

    public function testACarriedResultIsReadBackForTheSignedHeadToo(): void
    {
        $result = new HeadCheckResult(CheckVerdict::Passed, 5000, new PassedGates('cs'), 3);
        $this->results()->record(self::HEAD, $result);

        $this->results()->carryToSigned(self::HEAD, self::OTHER_HEAD);

        self::assertEquals($result, $this->results()->ofHead(self::OTHER_HEAD));
        self::assertEquals($result, $this->results()->ofHead(self::HEAD));
    }

    public function testCarryingAHeadWithoutAResultGivesTheSignedHeadNone(): void
    {
        $this->results()->carryToSigned(self::HEAD, self::OTHER_HEAD);

        self::assertNull($this->results()->ofHead(self::OTHER_HEAD));
    }

    public function testACarryRetriedAfterACheckOfTheSignedHeadKeepsThatCheck(): void
    {
        $this->results()->record(self::HEAD, new HeadCheckResult(CheckVerdict::Passed, 42, null, null));
        $this->results()->carryToSigned(self::HEAD, self::OTHER_HEAD);
        $direct = new HeadCheckResult(CheckVerdict::Failed, 99, new PassedGates('cs'), 2);
        $this->results()->record(self::OTHER_HEAD, $direct);

        $this->results()->carryToSigned(self::HEAD, self::OTHER_HEAD);

        self::assertEquals($direct, $this->results()->ofHead(self::OTHER_HEAD));
    }

    public function testACheckOfTheSignedHeadWrittenWhileTheCarryRunsIsKept(): void
    {
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => WriteInterleavingConnection::class]);
        $database->executeStatement('CREATE TABLE handback_check_result (head TEXT PRIMARY KEY, verdict TEXT, duration_ms INTEGER, passed_gates TEXT, test_count INTEGER)');
        $results = new StoredCheckResults($database, self::createStub(LoggerInterface::class));
        $results->record(self::HEAD, new HeadCheckResult(CheckVerdict::Passed, 42, null, null));
        $direct = new HeadCheckResult(CheckVerdict::Failed, 99, null, 2);
        self::assertInstanceOf(WriteInterleavingConnection::class, $database);
        $database->beforeNextWrite = static fn () => $results->record(self::OTHER_HEAD, $direct);

        $results->carryToSigned(self::HEAD, self::OTHER_HEAD);

        self::assertEquals($direct, $results->ofHead(self::OTHER_HEAD));
    }

    public function testACheckOfTheSignedHeadReplacesACarryThatLandsWhileItIsWritten(): void
    {
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => WriteInterleavingConnection::class]);
        $database->executeStatement('CREATE TABLE handback_check_result (head TEXT PRIMARY KEY, verdict TEXT, duration_ms INTEGER, passed_gates TEXT, test_count INTEGER)');
        $results = new StoredCheckResults($database, self::createStub(LoggerInterface::class));
        $results->record(self::HEAD, new HeadCheckResult(CheckVerdict::Passed, 42, null, null));
        $direct = new HeadCheckResult(CheckVerdict::Failed, 99, null, 2);
        self::assertInstanceOf(WriteInterleavingConnection::class, $database);
        $database->beforeNextWrite = static function () use ($database, $results): void {
            $database->beforeNextWrite = static fn () => $results->carryToSigned(self::HEAD, self::OTHER_HEAD);
        };

        $results->record(self::OTHER_HEAD, $direct);

        self::assertEquals($direct, $results->ofHead(self::OTHER_HEAD));
    }

    public function testACarryTheDatabaseRefusesIsLoggedAndNotThrown(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('The check result of a head was not carried to its signed commit.');

        $this->withoutTable($logger)->carryToSigned(self::HEAD, self::OTHER_HEAD);
    }

    protected function setUp(): void
    {
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
    }

    private function results(): StoredCheckResults
    {
        $results = self::getContainer()->get(StoredCheckResults::class);
        self::assertInstanceOf(StoredCheckResults::class, $results);

        return $results;
    }

    private function withoutTable(LoggerInterface $logger): StoredCheckResults
    {
        return new StoredCheckResults(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $logger);
    }

    /**
     * @return ?list<string>
     */
    private function gates(?PassedGates $gates): ?array
    {
        return $gates instanceof PassedGates ? iterator_to_array($gates, false) : null;
    }
}
