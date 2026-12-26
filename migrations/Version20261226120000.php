<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226120000 extends AbstractMigration
{
    private const string REVIEWER = 'round_reviewer';
    private const string NEEDS_SUBSTITUTE = 'needs_substitute';

    public function getDescription(): string
    {
        return "Mark on round_reviewer that the reviewer's own model could not be served, so it needs a substitute";
    }

    // Defaults to false, because the release before inserts its rows without the column after a rollback (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $mark = Column::editor()->setUnquotedName(self::NEEDS_SUBSTITUTE)->setTypeName(Types::BOOLEAN)->setDefaultValue(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::REVIEWER), addedColumns: [$mark])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $reviewer = $schema->getTable(self::REVIEWER);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($reviewer, droppedColumns: [$reviewer->getColumn(self::NEEDS_SUBSTITUTE)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
