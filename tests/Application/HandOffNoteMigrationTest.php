<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261228110000;
use Intakt\Core\Memory\Contract\HandOffNote;
use Intakt\Core\Memory\Infrastructure\StoredHandOffNotes;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\UuidV7;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes. Runs on the configured database, because the migration changes only rows and its statements must work on all four.
#[Group('persistence')]
#[CoversNothing]
final class HandOffNoteMigrationTest extends KernelTestCase
{
    private const string CONVERSATION = '0196a0a8-0000-7000-8000-000000000001';

    // As the release before writes and reads a note, because a rollback swaps the image and keeps the database.
    private const string INSERT = 'INSERT INTO memory_hand_off_note (project, task, note, conversation, run_number) VALUES (?, ?, ?, ?, ?)';
    private const string UPDATE = 'UPDATE memory_hand_off_note SET note = ?, conversation = ?, run_number = ? WHERE project = ? AND task = ? AND run_number <= ?';
    private const string SELECT = 'SELECT note, conversation, run_number FROM memory_hand_off_note WHERE project = ? AND task = ?';

    private Connection $connection;

    private StoredHandOffNotes $notes;

    public function testANoteFromBeforeTheUpgradeIsReadByTheSpellingItWasWrittenUnder(): void
    {
        $this->writtenByTheReleaseBefore('"Before."', 3);

        $this->up();

        self::assertEquals(new HandOffNote('App', 42, 'Before.', new UuidV7(self::CONVERSATION), 3), $this->notes->of('App', 42));
        self::assertNull($this->notes->of('app', 42));
    }

    public function testANoteDroppedBeforeTheUpgradeStillRefusesAnOlderRun(): void
    {
        $this->writtenByTheReleaseBefore('""', 3);

        $this->up();
        $this->notes->keep($this->noteOfRun(2));

        self::assertNull($this->notes->of('App', 42));
    }

    public function testTheReleaseBeforeNeitherReadsNorReplacesANoteOfThisRelease(): void
    {
        $kept = $this->noteOfRun(5);
        $this->notes->keep($kept);

        self::assertFalse($this->connection->fetchAssociative(self::SELECT, ['App', 42]));
        self::assertEquals(0, $this->connection->executeStatement(self::UPDATE, ['"Rolled back."', self::CONVERSATION, 9, 'App', 42, 9]));
        self::assertEquals($kept, $this->notes->of('App', 42));
    }

    public function testTheReleaseBeforeStillReadsItsOwnNoteAfterTheUpgrade(): void
    {
        $this->writtenByTheReleaseBefore('"Before."', 3);

        $this->up();

        self::assertEquals(['note' => '"Before."', 'conversation' => self::CONVERSATION, 'run_number' => 3], $this->connection->fetchAssociative(self::SELECT, ['App', 42]));
    }

    public function testTheRowUnderTheNameIsGoneOnceThisReleaseWroteAboutTheTask(): void
    {
        $this->writtenByTheReleaseBefore('"Before."', 3);
        $this->up();

        $this->notes->drop('App', 42, 4);

        self::assertFalse($this->connection->fetchAssociative(self::SELECT, ['App', 42]));
    }

    public function testALaterRowOfTheReleaseBeforeHidesTheNote(): void
    {
        $this->notes->keep($this->noteOfRun(4));

        $this->writtenByTheReleaseBefore('"Rolled back."', 5);

        self::assertNull($this->notes->of('App', 42));
    }

    public function testARefusedNoteLeavesTheLaterRowOfTheReleaseBefore(): void
    {
        $this->notes->keep($this->noteOfRun(4));
        $this->writtenByTheReleaseBefore('""', 5);

        $this->notes->keep($this->noteOfRun(3));

        self::assertNull($this->notes->of('App', 42));
    }

    public function testALateNoteBetweenTheTwoRowsStaysHiddenByTheLaterRowOfTheReleaseBefore(): void
    {
        $this->notes->keep($this->noteOfRun(3));
        $this->writtenByTheReleaseBefore('""', 5);

        $this->notes->keep($this->noteOfRun(4));

        self::assertNull($this->notes->of('App', 42));
    }

    public function testANoteOfTheSameRunReplacesTheRowOfTheReleaseBefore(): void
    {
        $this->writtenByTheReleaseBefore('"Rolled back."', 5);

        $this->notes->keep($this->noteOfRun(5));

        self::assertFalse($this->connection->fetchAssociative(self::SELECT, ['App', 42]));
    }

    public function testMigratingDownLeavesOnlyTheRowsUnderTheNames(): void
    {
        $this->writtenByTheReleaseBefore('"Before."', 3);
        $this->up();
        $this->notes->keep(new HandOffNote('App', 43, 'After.', new UuidV7(), 1));

        $this->down();

        self::assertEquals([['App', 42, '"Before."', self::CONVERSATION, 3]], $this->connection->fetchAllNumeric('SELECT project, task, note, conversation, run_number FROM memory_hand_off_note'));
    }

    protected function setUp(): void
    {
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->notes = new StoredHandOffNotes($connection);
    }

    private function writtenByTheReleaseBefore(string $note, int $runNumber): void
    {
        $this->connection->executeStatement(self::INSERT, ['App', 42, $note, self::CONVERSATION, $runNumber]);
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

    private function noteOfRun(int $runNumber): HandOffNote
    {
        return new HandOffNote('App', 42, "Of run {$runNumber}.", new UuidV7(), $runNumber);
    }

    private function down(): void
    {
        $migration = $this->migration();
        $migration->down(new Schema());
        $this->execute($migration);
    }
}
