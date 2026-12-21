<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221110000 extends AbstractMigration
{
    private const string SLOT = 'landing_slot';
    private const string MERGED = 'merged';
    private const string MERGED_TURN = 'merged_turn';

    public function getDescription(): string
    {
        return 'Add the clean merge of main prepared in the landing turn, and the turn that prepared it, to landing_slot';
    }

    // Nullable, because the release before never prepares a merge it keeps, so its rows read as a turn without one (docs/design/02-principles.md, add, don't move, on upgrade). The merge carries its turn, because the release before takes and frees slots without clearing it.
    public function up(Schema $schema): void
    {
        $merged = Column::editor()->setUnquotedName(self::MERGED)->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create();
        $mergedTurn = Column::editor()->setUnquotedName(self::MERGED_TURN)->setTypeName(Types::INTEGER)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::SLOT), addedColumns: [$merged, $mergedTurn])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $slot = $schema->getTable(self::SLOT);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($slot, droppedColumns: [$slot->getColumn(self::MERGED), $slot->getColumn(self::MERGED_TURN)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
