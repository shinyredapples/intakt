<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Memory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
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

    public function testALaterRowFromBeforeTheUpgradeOfAProjectThatDiffersOnlyInCaseDoesNotHideTheNote(): void
    {
        $this->connection->insert(HandOffNoteRecord::TABLE, ['project' => 'app', 'task' => 42, 'note' => '"Before."', 'conversation' => new UuidV7()->toRfc4122(), 'run_number' => 9]);

        $this->notes->keep($this->noteOf('App', 1));

        self::assertSame('The note of App.', $this->notes->of('App', 42)?->text);
    }

    public function testALaterNoteReplacesTheHeadTogetherWithTheText(): void
    {
        $this->notes->keep(new HandOffNote('app', 42, 'First.', new UuidV7(), 1, str_repeat('a', 40)));
        $second = new HandOffNote('app', 42, 'Second.', new UuidV7(), 1, str_repeat('b', 64));

        $this->notes->keep($second);

        self::assertEquals($second, $this->notes->of('app', 42));
    }

    #[TestWith(['"Before."', 'Before.'], 'the text alone, as the release before stored it')]
    #[TestWith(['{"text":"No head."}', 'No head.'], 'no head')]
    #[TestWith(['{"text":"A number.","head":7}', 'A number.'], 'a head that is no text')]
    #[TestWith(['{"head":"aaaa"}', null], 'no text')]
    #[TestWith(['{"text":["a list"],"head":"aaaa"}', null], 'a text that is no text')]
    #[TestWith(['7', null], 'a number')]
    public function testARowWithoutAReadableHeadGivesANoteWithoutOneAndARowWithoutATextNone(string $stored, ?string $text): void
    {
        $this->connection->insert(HandOffNoteRecord::TABLE, ['project' => HandOffNoteRecord::projectKey('app'), 'task' => 42, 'note' => $stored, 'conversation' => new UuidV7()->toRfc4122(), 'run_number' => 1]);

        $note = $this->notes->of('app', 42);

        self::assertSame([$text, null], [$note?->text, $note?->head]);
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
            $this->compareProjectsWithoutCase($connection);
        }
    }

    private function compareProjectsWithoutCase(Connection $connection): void
    {
        $definition = $connection->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [HandOffNoteRecord::TABLE]);
        self::assertIsString($definition);
        $connection->executeStatement('DROP TABLE '.HandOffNoteRecord::TABLE);
        $connection->executeStatement(str_replace('project VARCHAR(255)', 'project VARCHAR(255) COLLATE NOCASE', $definition, $replaced));
        self::assertSame(1, $replaced);
    }

    private function noteOf(string $project, int $runNumber = 1): HandOffNote
    {
        return new HandOffNote($project, 42, "The note of {$project}.", new UuidV7(), $runNumber);
    }
}
