<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261226100000;
use DoctrineMigrations\Version20261228110000;
use Intakt\Core\Memory\Contract\HandOffNote;
use Intakt\Core\Memory\Infrastructure\StoredHandOffNotes;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\UuidV7;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class HandOffNoteMigrationTest extends TestCase
{
    private const string CONVERSATION = '0196a0a8-0000-7000-8000-000000000001';

    // As the release before writes and reads a note, because a rollback swaps the image and keeps the database.
    private const string INSERT = 'INSERT INTO memory_hand_off_note (project, task, note, conversation, run_number) VALUES (?, ?, ?, ?, ?)';
    private const string UPDATE = 'UPDATE memory_hand_off_note SET note = ?, conversation = ?, run_number = ? WHERE project = ? AND task = ? AND run_number <= ?';
    private const string SELECT = 'SELECT note, conversation, run_number FROM memory_hand_off_note WHERE project = ? AND task = ?';

    public function testANoteKeptBeforeTheUpgradeIsStillReadAndTheOtherSpellingKeepsItsOwn(): void
    {
        $connection = $this->notesComparedWithoutCase();
        $connection->executeStatement(self::INSERT, ['App', 42, '"Before."', self::CONVERSATION, 3]);
        $notes = new StoredHandOffNotes($connection);

        $this->up($connection);
        $notes->keep(new HandOffNote('app', 42, 'After.', new UuidV7(), 0));

        self::assertEquals(new HandOffNote('App', 42, 'Before.', new UuidV7(self::CONVERSATION), 3), $notes->of('App', 42));
        self::assertSame('After.', $notes->of('app', 42)?->text);
    }

    public function testEachSpellingKeepsTheTaskItHadANoteForBeforeTheUpgrade(): void
    {
        $connection = $this->notesComparedWithoutCase();
        $connection->executeStatement(self::INSERT, ['App', 1, '"Upper."', self::CONVERSATION, 0]);
        $connection->executeStatement(self::INSERT, ['app', 2, '"Lower."', self::CONVERSATION, 0]);

        $this->up($connection);

        $notes = new StoredHandOffNotes($connection);
        self::assertSame(['Upper.', 'Lower.'], [$notes->of('App', 1)?->text, $notes->of('app', 2)?->text]);
    }

    public function testADroppedNoteStillRefusesAnOlderRunAfterTheUpgrade(): void
    {
        $connection = $this->notesComparedWithoutCase();
        $connection->executeStatement(self::INSERT, ['App', 42, '""', self::CONVERSATION, 3]);
        $notes = new StoredHandOffNotes($connection);

        $this->up($connection);
        $notes->keep(new HandOffNote('App', 42, 'Older.', new UuidV7(), 2));

        self::assertNull($notes->of('App', 42));
    }

    public function testTheReleaseBeforeReadsReplacesAndAddsNotesOnTheUpgradedTable(): void
    {
        $connection = $this->notesComparedWithoutCase();
        $this->up($connection);
        $notes = new StoredHandOffNotes($connection);
        $notes->keep(new HandOffNote('App', 42, 'New release.', new UuidV7(self::CONVERSATION), 1));

        self::assertEquals(['note' => '"New release."', 'conversation' => self::CONVERSATION, 'run_number' => 1], $connection->fetchAssociative(self::SELECT, ['App', 42]));
        self::assertEquals(1, $connection->executeStatement(self::UPDATE, ['"Rolled back."', self::CONVERSATION, 2, 'App', 42, 2]));
        self::assertEquals(1, $connection->executeStatement(self::INSERT, ['App', 43, '"Rolled back."', self::CONVERSATION, 0]));

        self::assertSame('Rolled back.', $notes->of('App', 42)?->text);
    }

    public function testTheWayBackKeepsANoteAndDropsThoseTheOldKeyCannotTellApart(): void
    {
        $connection = $this->notesComparedWithoutCase();
        $this->up($connection);
        $notes = new StoredHandOffNotes($connection);
        foreach ([['App', 42], ['app', 42], ['App', 7]] as [$project, $task]) {
            $notes->keep(new HandOffNote($project, $task, 'A note.', new UuidV7(self::CONVERSATION), 1));
        }

        $migration = $this->migrationOn($connection);
        $migration->down(new Schema());
        $this->execute($migration, $connection);

        self::assertEquals([['project' => 'App', 'task' => 7, 'note' => '"A note."', 'conversation' => self::CONVERSATION, 'run_number' => 1]], $connection->fetchAllAssociative('SELECT * FROM memory_hand_off_note'));
    }

    // Compared without case, because MySQL and MariaDB compare the column so by default and SQLite does only when told.
    private function notesComparedWithoutCase(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $created = new Version20261226100000($connection, new NullLogger());
        $created->up(new Schema());
        foreach ($created->getSql() as $query) {
            $connection->executeStatement(str_replace('project VARCHAR(255)', 'project VARCHAR(255) COLLATE NOCASE', $query->getStatement()));
        }

        return $connection;
    }

    private function up(Connection $connection): void
    {
        $migration = $this->migrationOn($connection);
        $migration->up(new Schema());
        $this->execute($migration, $connection);
    }

    private function migrationOn(Connection $connection): AbstractMigration
    {
        return new Version20261228110000($connection, new NullLogger());
    }

    private function execute(AbstractMigration $migration, Connection $connection): void
    {
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), array_values($query->getParameters()));
        }
    }
}
