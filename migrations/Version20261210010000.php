<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the start of the wait of a head the clone has not fetched yet to watcher_pending_head';
    }

    public function up(Schema $schema): void
    {
        $column = Column::editor()->setUnquotedName('waiting_since')->setTypeName(Types::STRING)->setLength(26)->setDefaultValue('')->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('watcher_pending_head'), addedColumns: [$column])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('watcher_pending_head');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('waiting_since')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
