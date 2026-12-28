<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Memory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Memory\Contract\HandOffNote;
use Intakt\Core\Memory\Domain\HandOffNoteRecord;
use Intakt\Core\Memory\Infrastructure\StoredHandOffNotes;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Uid\UuidV7;

// The project column compares without case here, as MySQL's default collation does: SQLite's table is rebuilt with NOCASE, MySQL and MariaDB already compare so, and PostgreSQL compares exactly anyway.
#[Group('persistence')]
#[CoversClass(StoredHandOffNotes::class)]
#[CoversClass(HandOffNoteRecord::class)]
#[UsesClass(HandOffNote::class)]
final class StoredHandOffNotesTest extends KernelTestCase
{
    private Connection $connection;

    private StoredHandOffNotes $notes;

    public function testTwoProjectsThatDifferOnlyInCaseEachReadTheirOwnNoteAndConversation(): void
    {
        $upper = $this->noteOf('App');
        $lower = $this->noteOf('app');

        $this->notes->keep($upper);
        $this->notes->keep($lower);

        self::assertEquals([$upper, $lower], [$this->notes->of('App', 42), $this->notes->of('app', 42)]);
    }

    public function testANoteIsNotReadForAProjectThatDiffersOnlyInCase(): void
    {
        $this->notes->keep($this->noteOf('App'));

        self::assertNull($this->notes->of('app', 42));
    }

    public function testALaterRunOfAProjectThatDiffersOnlyInCaseDoesNotRefuseTheNote(): void
    {
        $this->notes->keep($this->noteOf('App', 5));

        $this->notes->keep($this->noteOf('app', 1));

        self::assertSame('The note of app.', $this->notes->of('app', 42)?->text);
    }

    public function testDroppingANoteLeavesTheOneOfAProjectThatDiffersOnlyInCase(): void
    {
        $this->notes->keep($this->noteOf('app'));

        $this->notes->drop('App', 42, 1);

        self::assertSame('The note of app.', $this->notes->of('app', 42)?->text);
    }

    public function testANoteTheReleaseBeforeDroppedStaysUnreadOnceTheOtherSpellingKeepsItsOwn(): void
    {
        $this->notes->keep($this->noteOf('App', 4));
        $this->writtenByTheReleaseBefore('App', '', 6);

        $this->notes->keep($this->noteOf('app', 1));

        self::assertNull($this->notes->of('App', 42));
        self::assertSame('The note of app.', $this->notes->of('app', 42)?->text);
    }

    public function testARunBeforeTheOneOfTheReleaseBeforeIsStillRefusedOnceTheOtherSpellingKeptItsNote(): void
    {
        $this->writtenByTheReleaseBefore('App', '', 6);
        $this->notes->keep($this->noteOf('app', 1));

        $this->notes->keep($this->noteOf('App', 5));

        self::assertNull($this->notes->of('App', 42));
    }

    #[TestWith([''], 'a dropped note')]
    #[TestWith(['Newer.'], 'a kept note')]
    public function testARunBetweenTheStoredOneAndTheOneOfTheReleaseBeforeChangesNothing(string $text): void
    {
        $this->notes->keep($this->noteOf('App', 4));
        $this->writtenByTheReleaseBefore('App', $text, 6);
        $stored = $this->rows();

        $this->notes->keep($this->noteOf('App', 5));
        $this->notes->drop('App', 42, 5);

        self::assertEquals($stored, $this->rows());
        self::assertNull($this->notes->of('App', 42));
    }

    #[TestWith([6], 'the same run')]
    #[TestWith([7], 'the next run')]
    public function testARunNotBeforeTheOneOfTheReleaseBeforeKeepsItsNote(int $runNumber): void
    {
        $this->notes->keep($this->noteOf('App', 4));
        $this->writtenByTheReleaseBefore('App', '', 6);

        $this->notes->keep($this->noteOf('App', $runNumber));

        self::assertSame($runNumber, $this->notes->of('App', 42)?->runNumber);
        self::assertCount(1, $this->rows());
    }

    protected function setUp(): void
    {
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->notes = new StoredHandOffNotes($connection);
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->comparingProjectsWithoutCase();
        }
    }

    private function comparingProjectsWithoutCase(): void
    {
        $definition = $this->connection->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [HandOffNoteRecord::TABLE]);
        self::assertIsString($definition);
        $this->connection->executeStatement('DROP TABLE '.HandOffNoteRecord::TABLE);
        $this->connection->executeStatement(str_replace(['project VARCHAR(255)', 'project_name VARCHAR(255)'], ['project VARCHAR(255) COLLATE NOCASE', 'project_name VARCHAR(255) COLLATE NOCASE'], $definition, $replaced));
        self::assertSame(2, $replaced);
    }

    // Under the name and without a project name, because that release knows neither the digest nor the column.
    private function writtenByTheReleaseBefore(string $project, string $text, int $runNumber): void
    {
        $this->connection->insert(
            HandOffNoteRecord::TABLE,
            ['project' => $project, 'task' => 42, 'note' => $text, 'conversation' => new UuidV7()->toRfc4122(), 'run_number' => $runNumber],
            ['note' => Types::JSON],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->connection->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY project', HandOffNoteRecord::TABLE));
    }

    private function noteOf(string $project, int $runNumber = 1): HandOffNote
    {
        return new HandOffNote($project, 42, "The note of {$project}.", new UuidV7(), $runNumber);
    }
}
