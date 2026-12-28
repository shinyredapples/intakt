<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Copy each hand-off note to a row keyed by the digest of its project name, so names that differ only in case keep separate notes';
    }

    // Copied and not renamed, because the release before still reads its rows by the name after a rollback (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        /** @var list<array{string, int|string, string, string, int|string}> $notes */
        $notes = $this->connection->fetchAllNumeric('SELECT project, task, note, conversation, run_number FROM memory_hand_off_note');
        $current = $this->current();
        // Nullable, because the release before still inserts its rows without the column after a rollback.
        $this->alter($current, $current->edit()->addColumn(
            Column::editor()->setUnquotedName('project_name')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
        )->create());

        foreach ($notes as [$project, $task, $note, $conversation, $runNumber]) {
            $this->addSql('INSERT INTO memory_hand_off_note (project, task, note, conversation, run_number, project_name) VALUES (?, ?, ?, ?, ?, ?)', ['name-sha256/'.hash('sha256', $project), $task, $note, $conversation, $runNumber, $project]);
        }
    }

    public function down(Schema $schema): void
    {
        $notes = $this->notesTheNameTellsApart();
        $this->addSql('DELETE FROM memory_hand_off_note WHERE project_name IS NOT NULL');

        foreach ($notes as [$project, $task, $note, $conversation, $runNumber]) {
            $this->addSql('DELETE FROM memory_hand_off_note WHERE project = ? AND task = ?', [$project, $task]);
            $this->addSql('INSERT INTO memory_hand_off_note (project, task, note, conversation, run_number) VALUES (?, ?, ?, ?, ?)', [$project, $task, $note, $conversation, $runNumber]);
        }

        $current = $this->current();
        $this->alter($current, $current->edit()->dropColumnByUnquotedName('project_name')->create());
    }

    // Compared by the database, because its collation decides which spellings the key by name holds for one; without a note the release before wrote about in the same or a later run, because its own row is then the current one, nor one beside its row of another spelling.
    /**
     * @return array<int, array{string, int|string, string, string, int|string, string|null}>
     */
    private function notesTheNameTellsApart(): array
    {
        /** @var list<array{string, int|string, string, string, int|string, string|null}> $notes */
        $notes = $this->connection->fetchAllNumeric(<<<'SQL'
            SELECT kept.project_name, kept.task, kept.note, kept.conversation, kept.run_number, beside.project
            FROM memory_hand_off_note kept
            LEFT JOIN memory_hand_off_note beside ON beside.project = kept.project_name AND beside.task = kept.task
            WHERE kept.project_name IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM memory_hand_off_note other WHERE other.project_name = kept.project_name AND other.task = kept.task AND other.project <> kept.project)
            AND NOT EXISTS (SELECT 1 FROM memory_hand_off_note named WHERE named.project = kept.project_name AND named.task = kept.task AND named.run_number >= kept.run_number AND named.conversation <> kept.conversation)
            SQL);

        return array_filter($notes, static fn (array $note): bool => null === $note[5] || $note[0] === $note[5]);
    }

    private function current(): Table
    {
        return $this->connection->createSchemaManager()->introspectTableByUnquotedName('memory_hand_off_note');
    }

    private function alter(Table $from, Table $to): void
    {
        foreach ($this->platform->getAlterTableSQL($this->connection->createSchemaManager()->createComparator()->compareTables($from, $to)) as $sql) {
            $this->addSql($sql);
        }
    }
}
