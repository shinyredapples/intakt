<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227120000 extends AbstractMigration
{
    private const string LANE = 'review_lane_head';
    private const string WAITS_FOR_MAIN = 'waits_for_main';

    public function getDescription(): string
    {
        return 'Mark on review_lane_head that the head waits only because main could not be booted, so it holds no review cap';
    }

    // Defaults to false, because the release before inserts its rows without the column after a rollback (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $mark = Column::editor()->setUnquotedName(self::WAITS_FOR_MAIN)->setTypeName(Types::BOOLEAN)->setDefaultValue(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::LANE), addedColumns: [$mark])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $lane = $schema->getTable(self::LANE);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($lane, droppedColumns: [$lane->getColumn(self::WAITS_FOR_MAIN)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
