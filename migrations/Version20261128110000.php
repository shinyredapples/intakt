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

final class Version20261128110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create build_slot, the task each build slot holds';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->buildSlot()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('build_slot'));
    }

    private function buildSlot(): Table
    {
        return Table::editor()
            ->setUnquotedName('build_slot')
            ->setColumns(
                Column::editor()->setUnquotedName('number')->setTypeName(Types::SMALLINT)->create(),
                Column::editor()->setUnquotedName('task')->setTypeName(UuidType::NAME)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('branch')->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('number'))->create(),
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('build_slot_task')->setUnquotedColumnNames('task')->setType(IndexType::UNIQUE)->create(),
                Index::editor()->setUnquotedName('build_slot_branch')->setUnquotedColumnNames('project', 'branch')->setType(IndexType::UNIQUE)->create(),
            )
            ->create();
    }
}
