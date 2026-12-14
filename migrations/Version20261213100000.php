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
        return 'Keep on review_round whether the findings the forge took with its verdict leave a P1 or P2 open for the owner';
    }

    // Nullable for good and without a backfill, because a rollback keeps the database and the release before publishes its rounds without the column (docs/design/02-principles.md, add, don't move, on upgrade); a round published before it has its owner findings recovered from its stored act list when they are read (VerdictForTheLoop::publishedOwnerFindingsOf(), issue #5046).
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('review_round');
        $ownerFindings = Column::editor()->setUnquotedName('published_owner_findings')->setTypeName(Types::STRING)->setLength(8)->setNotNull(false)->create();
        $ownerFindingsAt = Column::editor()->setUnquotedName('published_owner_findings_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: [$ownerFindings, $ownerFindingsAt])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_round');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('published_owner_findings'), $table->getColumn('published_owner_findings_at')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
