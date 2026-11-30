<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\GitHubWorkSource\WriteLockOfAServer;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[Group('persistence')]
#[CoversClass(BuildSlots::class)]
#[UsesClass(BuildSlot::class)]
final class BuildSlotsAdmissionLockTest extends KernelTestCase
{
    // Compared by its code, because DBAL hands PostgreSQL's lock_not_available on as a plain driver exception.
    private const string POSTGRESQL_LOCK_NOT_AVAILABLE = '55P03';

    public function testOnAServerTheAdmissionLockIsAWriteLockedReadOfEverySlot(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'admission');
        $statements = new WriteLockOfAServer();
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file], new Configuration()->setMiddlewares([$statements]));
        try {
            $connection->executeStatement('CREATE TABLE build_slot (number BIGINT NOT NULL PRIMARY KEY)');

            new BuildSlots($connection)->lockAdmission();

            self::assertCount(1, $statements->writeLockedReadsOf('build_slot'));
        } finally {
            $connection->close();
            unlink($file);
        }
    }

    // The claim must stay the first statement of its transaction on SQLite, because only that write takes the write lock before anything is read.
    public function testOnSqliteTheAdmissionLockSendsNoStatement(): void
    {
        $log = new BufferingLogger();
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], new Configuration()->setMiddlewares([new Middleware($log)]));
        $connection->executeStatement('CREATE TABLE build_slot (number BIGINT NOT NULL PRIMARY KEY)');
        $log->cleanLogs();

        new BuildSlots($connection)->lockAdmission();

        self::assertSame([], array_filter($log->cleanLogs(), static fn (mixed $record): bool => str_contains(json_encode($record, JSON_THROW_ON_ERROR), 'build_slot')));
        $connection->close();
        $log->cleanLogs();
    }

    // Forced order on every engine: the first claim holds the admission, so the second waits for it and gives up after the short lock timeout this test sets. On a server the admission lock holds it; on SQLite the claim's write, the first statement of its transaction, does.
    public function testASecondClaimWaitsForTheAdmissionAnotherClaimHolds(): void
    {
        $slots = new BuildSlots($this->connection());
        $slots->open(1);
        $slots->open(2);
        $second = DriverManager::getConnection($this->connection()->getParams());
        $second->executeStatement($this->noWaitingOn($second->getDatabasePlatform()));
        $refused = false;

        $this->admit($this->connection(), 1);
        try {
            $this->admit($second, 2);
        } catch (LockWaitTimeoutException) {
            $refused = true;
        } catch (DriverException $exception) {
            $refused = self::POSTGRESQL_LOCK_NOT_AVAILABLE === $exception->getSQLState();
        } finally {
            $this->connection()->rollBack();
            $second->close();
        }

        self::assertTrue($refused);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema([$this->manager()->getClassMetadata(BuildSlot::class)]);
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function noWaitingOn(AbstractPlatform $platform): string
    {
        return match (true) {
            $platform instanceof SQLitePlatform => 'PRAGMA busy_timeout = 0',
            $platform instanceof AbstractMySQLPlatform => 'SET SESSION innodb_lock_wait_timeout = 1',
            default => "SET lock_timeout = '200ms'",
        };
    }

    // In the claim's order, because on SQLite only the claim's write, not the admission lock, holds the other claimers off.
    private function admit(Connection $connection, int $slot): void
    {
        $connection->beginTransaction();
        new BuildSlots($connection)->lockAdmission();
        $connection->executeStatement('UPDATE build_slot SET task = NULL WHERE number = ?', [$slot]);
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
