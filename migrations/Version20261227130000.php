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
    private const array TABLES = ['landing_head', 'landing_attempt'];
    private const string SENT_BY_ROUND = 'sent_by_round';

    public function getDescription(): string
    {
        return 'Add the review round that sent a head to landing to landing_head and landing_attempt';
    }

    // Nullable, because the release before never writes it (docs/design/02-principles.md, add, don't move, on upgrade) and a head a person hands over has no round.
    public function up(Schema $schema): void
    {
        $sentByRound = Column::editor()->setUnquotedName(self::SENT_BY_ROUND)->setTypeName(Types::STRING)->setLength(36)->setNotNull(false)->create();

        foreach (self::TABLES as $table) {
            $this->alter(new TableDiff($schema->getTable($table), addedColumns: [$sentByRound]));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->alter(new TableDiff($schema->getTable($table), droppedColumns: [$schema->getTable($table)->getColumn(self::SENT_BY_ROUND)]));
        }
    }

    private function alter(TableDiff $change): void
    {
        foreach ($this->platform->getAlterTableSQL($change) as $sql) {
            $this->addSql($sql);
        }
    }
}
