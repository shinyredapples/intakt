<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214120000 extends AbstractMigration
{
    private const string DELIVERY = 'delivery_id';
    private const string DELIVERY_STARTED = 'delivery_started_at';
    private const string HOLD_ENDED = 'hold_ended_at';

    public function getDescription(): string
    {
        return 'Add the async delivery that holds a reviewer\'s attempt, the start of that attempt, and when a startup recovery ended that hold, to round_reviewer';
    }

    // Nullable and not backfilled, because a hold taken before has no known delivery and keeps the review ceiling.
    public function up(Schema $schema): void
    {
        $delivery = Column::editor()->setUnquotedName(self::DELIVERY)->setTypeName(Types::STRING)->setLength(20)->setNotNull(false)->create();
        $deliveryStarted = Column::editor()->setUnquotedName(self::DELIVERY_STARTED)->setTypeName('utc_datetime_immutable')->setNotNull(false)->create();
        $holdEnded = Column::editor()->setUnquotedName(self::HOLD_ENDED)->setTypeName('utc_datetime_immutable')->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('round_reviewer'), addedColumns: [$delivery, $deliveryStarted, $holdEnded])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('round_reviewer');
        $dropped = [$table->getColumn(self::DELIVERY), $table->getColumn(self::DELIVERY_STARTED), $table->getColumn(self::HOLD_ENDED)];

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: $dropped)) as $sql) {
            $this->addSql($sql);
        }
    }
}
