<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228110000 extends AbstractMigration
{
    private const string NOTES = 'memory_hand_off_note';

    public function getDescription(): string
    {
        return 'Key a hand-off note by the digest of its project name too, so names that differ only in case keep separate notes';
    }

    // Added with a default beside the name, because the release before still writes and reads notes by the name after a rollback (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $current = $this->current();
        $this->alter($current, $current->edit()
            ->addColumn(Column::editor()->setUnquotedName('project_key')->setTypeName(Types::STRING)->setLength(64)->setDefaultValue('')->create())
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('project'), UnqualifiedName::unquoted('task'), UnqualifiedName::unquoted('project_key'))->create())
            ->create());

        /** @var list<array{string, int|string}> $notes */
        $notes = $this->connection->fetchAllNumeric(sprintf('SELECT project, task FROM %s', self::NOTES));
        // Row by row and not name by name, because a collation that ignores case would give the rows of `App` and `app` one digest.
        foreach ($notes as [$project, $task]) {
            $this->addSql(sprintf('UPDATE %s SET project_key = ? WHERE project = ? AND task = ?', self::NOTES), [hash('sha256', $project), $project, $task]);
        }
    }

    // Notes the narrower key cannot tell apart all go, because a build can start without a note but not from the one of another project.
    public function down(Schema $schema): void
    {
        $sharingAKey = sprintf('SELECT DISTINCT a.project, a.task, a.project_key FROM %1$s a INNER JOIN %1$s b ON a.project = b.project AND a.task = b.task AND a.project_key <> b.project_key', self::NOTES);
        foreach ($this->connection->fetchAllNumeric($sharingAKey) as $row) {
            $this->addSql(sprintf('DELETE FROM %s WHERE project = ? AND task = ? AND project_key = ?', self::NOTES), $row);
        }

        $current = $this->current();
        $this->alter($current, $current->edit()
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('project'), UnqualifiedName::unquoted('task'))->create())
            ->dropColumnByUnquotedName('project_key')
            ->create());
    }

    private function current(): Table
    {
        return $this->connection->createSchemaManager()->introspectTableByUnquotedName(self::NOTES);
    }

    private function alter(Table $from, Table $to): void
    {
        foreach ($this->platform->getAlterTableSQL($this->connection->createSchemaManager()->createComparator()->compareTables($from, $to)) as $sql) {
            $this->addSql($sql);
        }
    }
}
