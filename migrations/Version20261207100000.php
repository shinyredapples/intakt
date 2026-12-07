<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark on build_slot a fresh build started on expiring room past the in-flight limit';
    }

    // Defaults to false, so a rollback keeps the database for the release before, which writes no mark (docs/design/02-principles.md, add, don't move, on upgrade). That release neither writes nor clears the mark, so a slot it reuses may keep a stale one, and after the next upgrade one more build counts against the room until that slot is released: an error toward holding the limit, never toward lifting it.
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('build_slot');
        $mark = Column::editor()->setUnquotedName('on_expiring_room')->setTypeName(Types::BOOLEAN)->setDefaultValue(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: [$mark])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('build_slot');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('on_expiring_room')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
