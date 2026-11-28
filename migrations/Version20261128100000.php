<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the build lane table of build slots with the task each one holds and its place';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->buildSlot()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('lanes_build_slot'));
    }

    // A unique index over project and branch, because two slots must never hold one branch; free slots hold none, and every supported engine lets rows without a value share the index.
    private function buildSlot(): Table
    {
        return Table::editor()
            ->setUnquotedName('lanes_build_slot')
            ->setColumns(
                Column::editor()->setUnquotedName('number')->setTypeName(Types::SMALLINT)->create(),
                Column::editor()->setUnquotedName('place')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('task')->setTypeName(Types::INTEGER)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('branch')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('remote')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('image')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('number'))->create(),
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('lanes_build_slot_branch')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('project', 'branch')->create(),
            )
            ->create();
    }
}
