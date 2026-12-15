<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261215100000 extends AbstractMigration
{
    private const string DELIVERY = 'delivery_id';
    private const string DELIVERY_CONVERSATION = 'delivery_conversation_id';
    private const string HOLD_ENDED = 'hold_ended_at';

    public function getDescription(): string
    {
        return 'Add the async delivery that holds a reviewer\'s attempt, the conversation of that attempt, and when a startup recovery ended that hold, to round_reviewer';
    }

    // Nullable and not backfilled, because a hold taken before has no known delivery and keeps the review ceiling.
    public function up(Schema $schema): void
    {
        $delivery = Column::editor()->setUnquotedName(self::DELIVERY)->setTypeName(Types::STRING)->setLength(20)->setNotNull(false)->create();
        $deliveryConversation = Column::editor()->setUnquotedName(self::DELIVERY_CONVERSATION)->setTypeName(UuidType::NAME)->setNotNull(false)->create();
        $holdEnded = Column::editor()->setUnquotedName(self::HOLD_ENDED)->setTypeName('utc_datetime_immutable')->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('round_reviewer'), addedColumns: [$delivery, $deliveryConversation, $holdEnded])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('round_reviewer');
        $dropped = [$table->getColumn(self::DELIVERY), $table->getColumn(self::DELIVERY_CONVERSATION), $table->getColumn(self::HOLD_ENDED)];

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: $dropped)) as $sql) {
            $this->addSql($sql);
        }
    }
}
