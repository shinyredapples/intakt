<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep on review_round whether its published request for changes leaves findings only the owner settles';
    }

    // Nullable for good, because a rollback keeps the database and the release before publishes its rounds without the column; a round without it is decided from its act list when it is read (StoredLatestRoundStatus), so no backfill moves rows (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('review_round');
        $column = Column::editor()->setUnquotedName('published_owner_findings')->setTypeName(Types::STRING)->setLength(8)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: [$column])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_round');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('published_owner_findings')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
