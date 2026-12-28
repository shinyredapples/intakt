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
    private const string OTHER_CONVERSATION = '0196a0a8-0000-7000-8000-000000000002';

    // As the release before writes and reads a note, because a rollback swaps the image and keeps the database.
    private const string INSERT = 'INSERT INTO memory_hand_off_note (project, task, note, conversation, run_number) VALUES (?, ?, ?, ?, ?)';
    private const string UPDATE = 'UPDATE memory_hand_off_note SET note = ?, conversation = ?, run_number = ? WHERE project = ? AND task = ? AND run_number <= ?';
    private const string SELECT = 'SELECT note, conversation, run_number FROM memory_hand_off_note WHERE project = ? AND task = ?';

    private Connection $connection;

    private StoredHandOffNotes $notes;

    public function testANoteKeptBeforeTheUpgradeIsStillReadAndTheOtherSpellingKeepsItsOwn(): void
    {
        $this->connection->executeStatement(self::INSERT, ['App', 42, '"Before."', self::CONVERSATION, 3]);

        $this->up();
        $this->notes->keep(new HandOffNote('app', 42, 'After.', new UuidV7(), 0));

        self::assertEquals(new HandOffNote('App', 42, 'Before.', new UuidV7(self::CONVERSATION), 3), $this->notes->of('App', 42));
        self::assertSame('After.', $this->notes->of('app', 42)?->text);
    }

    public function testEachSpellingKeepsTheTaskItHadANoteForBeforeTheUpgrade(): void
    {
        $this->connection->executeStatement(self::INSERT, ['App', 1, '"Upper."', self::CONVERSATION, 0]);
        $this->connection->executeStatement(self::INSERT, ['app', 2, '"Lower."', self::CONVERSATION, 0]);

        $this->up();

        self::assertSame(['Upper.', 'Lower.'], [$this->notes->of('App', 1)?->text, $this->notes->of('app', 2)?->text]);
    }

    public function testADroppedNoteStillRefusesAnOlderRunAfterTheUpgrade(): void
    {
        $this->connection->executeStatement(self::INSERT, ['App', 42, '""', self::CONVERSATION, 3]);

        $this->up();
        $this->notes->keep(new HandOffNote('App', 42, 'Older.', new UuidV7(), 2));

        self::assertNull($this->notes->of('App', 42));
    }

    public function testTheReleaseBeforeNeitherReadsNorReplacesTheNotesOfTwoSpellings(): void
    {
        $this->up();
        [$upper, $lower] = [new HandOffNote('App', 42, 'Upper.', new UuidV7(), 5), new HandOffNote('app', 42, 'Lower.', new UuidV7(), 1)];
        $this->notes->keep($upper);
        $this->notes->keep($lower);
        $kept = $this->connection->fetchAllAssociative('SELECT * FROM memory_hand_off_note ORDER BY project');

        foreach (['App', 'app'] as $project) {
            self::assertFalse($this->connection->fetchAssociative(self::SELECT, [$project, 42]));
            self::assertEquals(0, $this->connection->executeStatement(self::UPDATE, ['"Rolled back."', self::CONVERSATION, 9, $project, 42, 9]));
        }

        self::assertEquals($kept, $this->connection->fetchAllAssociative('SELECT * FROM memory_hand_off_note ORDER BY project'));
        self::assertEquals([$upper, $lower], [$this->notes->of('App', 42), $this->notes->of('app', 42)]);
    }

    public function testTheReleaseBeforeStillReadsANoteThisReleaseHasNotReplaced(): void
    {
        $this->connection->executeStatement(self::INSERT, ['App', 42, '"Before."', self::CONVERSATION, 3]);

        $this->up();

        self::assertEquals(['note' => '"Before."', 'conversation' => self::CONVERSATION, 'run_number' => 3], $this->connection->fetchAssociative(self::SELECT, ['App', 42]));
    }

    public function testTheReleaseBeforeDoesNotReadItsNoteOfATaskThisReleaseWroteAbout(): void
    {
        $this->connection->executeStatement(self::INSERT, ['App', 42, '"Before."', self::CONVERSATION, 3]);
        $this->up();

        $this->notes->drop('App', 42, 4);

        self::assertFalse($this->connection->fetchAssociative(self::SELECT, ['App', 42]));
    }

    public function testANoteIsNotReadOnceARunOfTheReleaseBeforeWroteAboutItsTaskAfterARollback(): void
    {
        $this->up();
        foreach ([[42, 5], [43, 4], [44, 3]] as [$task, $rolledBackRun]) {
            $this->notes->keep(new HandOffNote('App', $task, 'Outdated.', new UuidV7(self::CONVERSATION), 4));
            $this->connection->executeStatement(self::INSERT, ['App', $task, '"Of either project."', self::OTHER_CONVERSATION, $rolledBackRun]);
        }

        self::assertSame([null, null, 'Outdated.'], [$this->notes->of('App', 42)?->text, $this->notes->of('App', 43)?->text, $this->notes->of('App', 44)?->text]);
    }

    public function testANoteKeptAfterARollbackEndedIsReadAgain(): void
    {
        $this->up();
        $this->connection->executeStatement(self::INSERT, ['App', 42, '"Of either project."', self::OTHER_CONVERSATION, 5]);

        $this->notes->keep(new HandOffNote('app', 42, 'Later.', new UuidV7(), 1));

        self::assertSame('Later.', $this->notes->of('app', 42)?->text);
    }

    public function testARefusedNoteLeavesTheRowTheReleaseBeforeWrote(): void
    {
        $this->up();
        $this->notes->keep(new HandOffNote('App', 42, 'Outdated.', new UuidV7(), 4));
        $this->connection->executeStatement(self::INSERT, ['App', 42, '""', self::OTHER_CONVERSATION, 5]);

        $this->notes->keep(new HandOffNote('App', 42, 'Older.', new UuidV7(), 3));

        self::assertNull($this->notes->of('App', 42));
    }

    public function testTheWayBackLeavesOnlyTheRowsOfTheReleaseBefore(): void
    {
        $this->connection->executeStatement(self::INSERT, ['App', 7, '"Before."', self::CONVERSATION, 1]);
        $this->up();
        $this->notes->keep(new HandOffNote('App', 42, 'A note.', new UuidV7(), 1));
        $this->notes->keep(new HandOffNote('app', 42, 'A note.', new UuidV7(), 1));

        $migration = $this->migration();
        $migration->down(new Schema());
        $this->execute($migration);

        self::assertEquals([['project' => 'App', 'task' => 7, 'note' => '"Before."', 'conversation' => self::CONVERSATION, 'run_number' => 1]], $this->connection->fetchAllAssociative('SELECT * FROM memory_hand_off_note'));
    }

    // Compared without case, because MySQL and MariaDB compare the column so by default and SQLite does only when told.
    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->notes = new StoredHandOffNotes($this->connection);
        $created = new Version20261226100000($this->connection, new NullLogger());
        $created->up(new Schema());
        foreach ($created->getSql() as $query) {
            $this->connection->executeStatement(str_replace('project VARCHAR(255)', 'project VARCHAR(255) COLLATE NOCASE', $query->getStatement()));
        }
    }

    private function up(): void
    {
        $migration = $this->migration();
        $migration->up(new Schema());
        $this->execute($migration);
    }

    private function migration(): AbstractMigration
    {
        return new Version20261228110000($this->connection, new NullLogger());
    }

    private function execute(AbstractMigration $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), array_values($query->getParameters()));
        }
    }
}
