<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep on review_lane_head which open blocker held a red head and since when its CI was requested again';
    }

    // Nullable, because a rollback keeps the database and the release before writes its rows without them, and a head no blocker held has neither (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');
        $heldBy = Column::editor()->setUnquotedName('held_by')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create();
        $freshCiAfter = Column::editor()->setUnquotedName('fresh_ci_after')->setTypeName('utc_datetime_immutable')->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: [$heldBy, $freshCiAfter])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('held_by'), $table->getColumn('fresh_ci_after')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
