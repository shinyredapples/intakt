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

final class Version20261208110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the budget tables of the owner pause and drain and of ceiling overrides';
    }

    public function up(Schema $schema): void
    {
        foreach ([$this->ownerHold(), $this->ceilingOverride()] as $table) {
            foreach ($this->platform->getCreateTableSQL($table) as $sql) {
                $this->addSql($sql);
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['budget_ceiling_override', 'budget_owner_hold'] as $table) {
            $this->addSql($this->platform->getDropTableSQL($table));
        }
    }

    private function ownerHold(): Table
    {
        return Table::editor()
            ->setUnquotedName('budget_owner_hold')
            ->setColumns(
                $this->position(),
                Column::editor()->setUnquotedName('ended_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('hold')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('placed_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('until')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('placed_by')->setTypeName(Types::STRING)->setLength(16)->create(),
            )
            ->setPrimaryKeyConstraint($this->positionKey())
            ->create();
    }

    private function ceilingOverride(): Table
    {
        return Table::editor()
            ->setUnquotedName('budget_ceiling_override')
            ->setColumns(
                $this->position(),
                Column::editor()->setUnquotedName('provider')->setTypeName(Types::STRING)->setLength(32)->create(),
                Column::editor()->setUnquotedName('account')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('usage_window')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('percent')->setTypeName(Types::FLOAT)->create(),
                Column::editor()->setUnquotedName('until')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('placed_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('lifts_through')->setTypeName(Types::INTEGER)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint($this->positionKey())
            ->setIndexes(
                Index::editor()->setUnquotedName('budget_ceiling_override_account')->setUnquotedColumnNames('provider', 'account')->create(),
            )
            ->create();
    }

    private function position(): Column
    {
        return Column::editor()->setUnquotedName('position')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create();
    }

    private function positionKey(): PrimaryKeyConstraint
    {
        return PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('position'))->create();
    }
}
