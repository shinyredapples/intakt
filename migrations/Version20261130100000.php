<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130100000 extends AbstractMigration
{
    private const string COLUMN = 'agent_session_account';

    public function getDescription(): string
    {
        return 'Add the account that holds a reviewer\'s agent session to round_reviewer';
    }

    public function up(Schema $schema): void
    {
        $column = Column::editor()->setUnquotedName(self::COLUMN)->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('round_reviewer'), addedColumns: [$column])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('round_reviewer');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn(self::COLUMN)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
