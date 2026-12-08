<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the budget table of the holds the owner places and lifts, one row per kind';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->ownerHold()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('budget_owner_hold'));
    }

    private function ownerHold(): Table
    {
        return Table::editor()
            ->setUnquotedName('budget_owner_hold')
            ->setColumns(
                Column::editor()->setUnquotedName('hold')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('until')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('placed_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('hold'))->create(),
            )
            ->create();
    }
}
