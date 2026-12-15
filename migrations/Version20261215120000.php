<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215120000 extends AbstractMigration
{
    private const string TABLE = 'build_parked_task';

    private const string CHANGE = 'change_id';

    private const string HEAD = 'head_hash';

    public function getDescription(): string
    {
        return 'Keep on build_parked_task the pull request and head a rework question was parked on';
    }

    // Nullable for good and not backfilled, because a first build's question names no pull request, and a row parked before names none a reader could vouch for (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $change = Column::editor()->setUnquotedName(self::CHANGE)->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create();
        $head = Column::editor()->setUnquotedName(self::HEAD)->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::TABLE), addedColumns: [$change, $head])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable(self::TABLE);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn(self::CHANGE), $table->getColumn(self::HEAD)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
