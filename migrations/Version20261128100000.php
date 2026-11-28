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
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261128100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create lane_task, the place of each task in the build lane';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->laneTask()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('lane_task'));
    }

    private function laneTask(): Table
    {
        return Table::editor()
            ->setUnquotedName('lane_task')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UuidType::NAME)->create(),
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('task')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('state')->setTypeName(Types::STRING)->setLength(16)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('id'))->create(),
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('lane_task_project_task')->setUnquotedColumnNames('project', 'task')->setType(IndexType::UNIQUE)->create(),
            )
            ->create();
    }
}
