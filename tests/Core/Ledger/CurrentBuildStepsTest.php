<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Ledger\Contract\CurrentBuildStepRule;
use Intakt\Core\Ledger\Domain\CurrentBuildStep;
use Intakt\Core\Ledger\Infrastructure\CurrentBuildSteps;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

// The statements each engine is sent, because SQLite, which the other tests run on, serializes its writers and cannot show the locks the server engines need.
#[CoversClass(CurrentBuildSteps::class)]
#[UsesClass(CurrentBuildStep::class)]
final class CurrentBuildStepsTest extends TestCase
{
    /** @var list<string> */
    private array $statements = [];

    public function testOnPostgresqlTheMarkIsLockedBeforeAnyStepIsRead(): void
    {
        $this->keepOn(new PostgreSQLPlatform());

        self::assertStringEndsWith(' FOR UPDATE', $this->statements[0]);
        self::assertStringContainsString('FROM ledger_current_build_step', $this->statements[0]);
        self::assertStringEndsWith('ORDER BY position', $this->statements[1]);
    }

    public function testOnMysqlTheStepsAreReadAsCommittedAfterTheMarkIsLocked(): void
    {
        $this->keepOn(new MySQL80Platform());

        self::assertStringEndsWith(' FOR UPDATE', $this->statements[0]);
        self::assertStringEndsWith(' LOCK IN SHARE MODE', $this->statements[1]);
    }

    public function testOnSqliteNoLockIsAsked(): void
    {
        $this->keepOn(new SQLitePlatform());

        self::assertStringEndsWith('task_key = ?', $this->statements[0]);
        self::assertStringEndsWith('ORDER BY position', $this->statements[1]);
    }

    private function keepOn(AbstractPlatform $platform): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql): string {
            $this->statements[] = $sql;

            return '7';
        });
        $connection->method('fetchAllAssociative')->willReturnCallback(function (string $sql): array {
            $this->statements[] = $sql;

            return [];
        });

        new CurrentBuildSteps($this->createStub(CurrentBuildStepRule::class))->keepAfter($connection, 8);
    }
}
