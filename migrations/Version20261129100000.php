<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep on lane_task why a parked task waits';
    }

    // Nullable for good, because only a task released from its slot has a reason, and a rollback keeps the database for the release before, which writes no reason (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('lane_task');
        $reason = Column::editor()->setUnquotedName('waits_because')->setTypeName(Types::TEXT)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: [$reason])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('lane_task');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('waits_because')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
