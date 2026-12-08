<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the head the review lane took beside each seen pull request';
    }

    // Nullable for good (add, don't move): the release before writes no such column. Existing rows count as queued, because their heads were taken for review before the lane was wired.
    public function up(Schema $schema): void
    {
        $queued = Column::editor()->setUnquotedName('queued_head')->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('watcher_seen_change'), addedColumns: [$queued])) as $sql) {
            $this->addSql($sql);
        }
        $this->addSql('UPDATE watcher_seen_change SET queued_head = head');
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('watcher_seen_change');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('queued_head')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
