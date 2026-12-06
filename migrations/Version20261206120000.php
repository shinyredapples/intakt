<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep on review_lane_head when a look found the head\'s CI finished';
    }

    // Nullable for good, because a head whose CI is still pending has no such moment, and a rollback keeps the database for the release before, which writes none (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');
        $finished = Column::editor()->setUnquotedName('ci_finished_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create();
        $markRead = Column::editor()->setUnquotedName('ci_mark_read_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: [$finished, $markRead])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('ci_finished_at'), $table->getColumn('ci_mark_read_at')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
