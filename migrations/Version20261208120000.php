<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the budget table of the ceiling overrides the owner places, each with its expiry';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->ceilingOverride()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('budget_ceiling_override'));
    }

    private function ceilingOverride(): Table
    {
        return Table::editor()
            ->setUnquotedName('budget_ceiling_override')
            ->setColumns(
                Column::editor()->setUnquotedName('position')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('provider')->setTypeName(Types::STRING)->setLength(32)->create(),
                Column::editor()->setUnquotedName('account')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('usage_window')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('ceiling')->setTypeName(Types::FLOAT)->create(),
                Column::editor()->setUnquotedName('until')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('placed_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('position'))->create(),
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('budget_ceiling_override_window')->setUnquotedColumnNames('provider', 'account', 'usage_window')->create(),
            )
            ->create();
    }
}
