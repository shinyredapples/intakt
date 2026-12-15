<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215110000 extends AbstractMigration
{
    private const string BLOCKER = 'blocker';

    public function getDescription(): string
    {
        return 'Add whether a queued head was confirmed and marked a blocker to review_lane_head, so the review lane admits it first';
    }

    // False for every head queued before, because none was recorded; a head marked earlier keeps its forge label and simply waits in the ordinary order.
    public function up(Schema $schema): void
    {
        $blocker = Column::editor()->setUnquotedName(self::BLOCKER)->setTypeName(Types::BOOLEAN)->setNotNull(true)->setDefaultValue(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('review_lane_head'), addedColumns: [$blocker])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn(self::BLOCKER)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
