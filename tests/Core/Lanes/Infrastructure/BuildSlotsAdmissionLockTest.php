<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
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

    // Forced order on a database server: the first connection holds the admission lock, so the second waits for it and gives up after its lock timeout, which the fill handler retries.
    public function testASecondClaimWaitsForTheAdmissionLockAnotherClaimHolds(): void
    {
        $platform = $this->connection()->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite has no row lock; its claim takes the write lock instead.');
        }

        $slots = new BuildSlots($this->connection());
        $slots->open(1);
        $second = DriverManager::getConnection($this->connection()->getParams());
        $second->executeStatement($platform instanceof AbstractMySQLPlatform ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '200ms'");
        $refused = false;

        $this->connection()->beginTransaction();
        $slots->lockAdmission();
        $second->beginTransaction();
        try {
            new BuildSlots($second)->lockAdmission();
        } catch (RetryableException) {
            $refused = true;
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

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
