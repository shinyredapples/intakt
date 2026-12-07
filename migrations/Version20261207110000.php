<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261207110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark a build started past a full review cap by the build_start row of its claim';
    }

    // Both columns are nullable for good: the release before writes neither, so a rollback keeps the database, and a start row without a slot tells this release that the older one wrote it (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $slot = Column::editor()->setUnquotedName('slot')->setTypeName(Types::BIGINT)->setNotNull(false)->create();
        $mark = Column::editor()->setUnquotedName('past_review_cap_start')->setTypeName(UuidType::NAME)->setNotNull(false)->create();
        $olderStarts = Column::editor()->setUnquotedName('past_review_cap_older_starts')->setTypeName(Types::BIGINT)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('build_start'), addedColumns: [$slot])) as $sql) {
            $this->addSql($sql);
        }
        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('build_slot'), addedColumns: [$mark, $olderStarts])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $start = $schema->getTable('build_start');
        $slot = $schema->getTable('build_slot');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($start, droppedColumns: [$start->getColumn('slot')])) as $sql) {
            $this->addSql($sql);
        }
        foreach ($this->platform->getAlterTableSQL(new TableDiff($slot, droppedColumns: [$slot->getColumn('past_review_cap_start'), $slot->getColumn('past_review_cap_older_starts')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
