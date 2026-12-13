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
        return 'Keep on review_round the status the forge took with its verdict, and the publication time it was taken with';
    }

    // Nullable for good, because a rollback keeps the database and the release before stores and publishes its rounds without the columns; a round whose status is missing, or whose published_at no longer holds the marker KeptPublication writes, is read like an unpublished one until its next publication, so no backfill moves rows (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('review_round');
        $status = Column::editor()->setUnquotedName('published_status')->setTypeName(Types::STRING)->setLength(16)->setNotNull(false)->create();
        $statusAt = Column::editor()->setUnquotedName('published_status_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: [$status, $statusAt])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_round');
        // Before the drop, because the release before reads published_at as the publication time, and on a kept round it holds the KeptPublication marker while published_status_at holds the time.
        $this->addSql("UPDATE review_round SET published_at = published_status_at WHERE published_at = '1970-01-01 00:00:00' AND published_status_at IS NOT NULL");

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('published_status'), $table->getColumn('published_status_at')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
