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
        return 'Create the build lane tables: the build slots with the task each one holds and its place, the tasks passed over after a build that ended without a push, and the tasks a slot pushed';
    }

    public function up(Schema $schema): void
    {
        foreach ([$this->buildSlot(), $this->passedOverTask(), $this->pushedTask()] as $table) {
            foreach ($this->platform->getCreateTableSQL($table) as $sql) {
                $this->addSql($sql);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('lanes_pushed_task'));
        $this->addSql($this->platform->getDropTableSQL('lanes_passed_over_task'));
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

    private function passedOverTask(): Table
    {
        return Table::editor()
            ->setUnquotedName('lanes_passed_over_task')
            ->setColumns(
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('task')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('reason')->setTypeName(Types::TEXT)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('project'), UnqualifiedName::unquoted('task'))->create(),
            )
            ->create();
    }

    private function pushedTask(): Table
    {
        return Table::editor()
            ->setUnquotedName('lanes_pushed_task')
            ->setColumns(
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('task')->setTypeName(Types::INTEGER)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('project'), UnqualifiedName::unquoted('task'))->create(),
            )
            ->create();
    }
}
