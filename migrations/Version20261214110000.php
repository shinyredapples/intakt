<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add to watcher_started_round whether the round has ended, so it no longer holds a review slot';
    }

    // Every round stored before is marked ended, because the release before records no end, and a round it left open would hold its slot for good and stop admission; rounds still running at the update are not counted, so until they end more rounds than the slots may run.
    public function up(Schema $schema): void
    {
        $column = Column::editor()->setUnquotedName('round_ended')->setTypeName(Types::BOOLEAN)->setDefaultValue(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('watcher_started_round'), addedColumns: [$column])) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('UPDATE watcher_started_round SET round_ended = ?', [true], [ParameterType::BOOLEAN]);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('watcher_started_round');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('round_ended')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
