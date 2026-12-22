<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222180000 extends AbstractMigration
{
    private const string SLOT = 'landing_slot';
    private const string SHOWN_AT = 'merge_shown_at';

    public function getDescription(): string
    {
        return 'Add the pull request\'s update time when it first showed the landing turn\'s merge of main to landing_slot';
    }

    // Nullable, because the release before never writes it (docs/design/02-principles.md, add, don't move, on upgrade); a turn that records a merge clears whatever an earlier one left.
    public function up(Schema $schema): void
    {
        $shownAt = Column::editor()->setUnquotedName(self::SHOWN_AT)->setTypeName('utc_datetime_immutable')->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::SLOT), addedColumns: [$shownAt])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $slot = $schema->getTable(self::SLOT);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($slot, droppedColumns: [$slot->getColumn(self::SHOWN_AT)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
