<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep on review_round the status the forge took with its verdict';
    }

    // Nullable for good, because a rollback keeps the database and the release before stores its publications without the column; for a round published before this migration the reader decides the status from its verdict on first read and fills the empty column then, so no backfill moves rows (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('review_round');
        $status = Column::editor()->setUnquotedName('published_status')->setTypeName(Types::STRING)->setLength(16)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: [$status])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_round');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('published_status')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
