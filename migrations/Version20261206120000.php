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

    // The moment and the mark's look are nullable for good, because a head whose CI is still pending has neither; the look counter defaults to 0, so a rollback keeps the database for the release before, which writes none of them (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');
        $finished = Column::editor()->setUnquotedName('ci_finished_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create();
        $looks = Column::editor()->setUnquotedName('looks')->setTypeName(Types::INTEGER)->setDefaultValue(0)->create();
        $markLook = Column::editor()->setUnquotedName('ci_mark_look')->setTypeName(Types::INTEGER)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: [$finished, $looks, $markLook])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('ci_finished_at'), $table->getColumn('looks'), $table->getColumn('ci_mark_look')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
