<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225180000 extends AbstractMigration
{
    private const string SLOT = 'landing_slot';
    private const string MERGED_MAIN = 'merged_main';

    public function getDescription(): string
    {
        return 'Add the main commit a landing turn merged into its branch to landing_slot';
    }

    // Nullable, because the release before never writes it (docs/design/02-principles.md, add, don't move, on upgrade); a merge without it counts as one of a main that moved.
    public function up(Schema $schema): void
    {
        $mergedMain = Column::editor()->setUnquotedName(self::MERGED_MAIN)->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::SLOT), addedColumns: [$mergedMain])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $slot = $schema->getTable(self::SLOT);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($slot, droppedColumns: [$slot->getColumn(self::MERGED_MAIN)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
