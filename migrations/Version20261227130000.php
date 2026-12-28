<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227130000 extends AbstractMigration
{
    private const string SENT_BY_ROUND = 'sent_by_round';

    // The column that says which hand-over or turn the round belongs to, because the release before rewrites a row after a rollback and leaves the round behind.
    private const array ROUND_BELONGS_TO = [
        'landing_head' => ['sent_by_round_ready_at', 'utc_datetime_immutable'],
        'landing_attempt' => ['sent_by_round_turn', Types::INTEGER],
    ];

    public function getDescription(): string
    {
        return 'Add the review round that sent a head to landing to landing_head and landing_attempt';
    }

    // Nullable, because the release before never writes it (docs/design/02-principles.md, add, don't move, on upgrade) and a head a person hands over has no round.
    public function up(Schema $schema): void
    {
        $sentByRound = Column::editor()->setUnquotedName(self::SENT_BY_ROUND)->setTypeName(Types::STRING)->setLength(36)->setNotNull(false)->create();

        foreach (self::ROUND_BELONGS_TO as $table => [$name, $type]) {
            $belongsTo = Column::editor()->setUnquotedName($name)->setTypeName($type)->setNotNull(false)->create();
            $this->alter(new TableDiff($schema->getTable($table), addedColumns: [$sentByRound, $belongsTo]));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::ROUND_BELONGS_TO as $name => [$belongsTo]) {
            $table = $schema->getTable($name);
            $this->alter(new TableDiff($table, droppedColumns: [$table->getColumn(self::SENT_BY_ROUND), $table->getColumn($belongsTo)]));
        }
    }

    private function alter(TableDiff $change): void
    {
        foreach ($this->platform->getAlterTableSQL($change) as $sql) {
            $this->addSql($sql);
        }
    }
}
