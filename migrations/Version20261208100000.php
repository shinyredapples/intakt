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

final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the budget table of the share of its account\'s week each build used';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->weeklyBuildShare()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('budget_weekly_build_share'));
    }

    private function weeklyBuildShare(): Table
    {
        return Table::editor()
            ->setUnquotedName('budget_weekly_build_share')
            ->setColumns(
                Column::editor()->setUnquotedName('position')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('provider')->setTypeName(Types::STRING)->setLength(32)->create(),
                Column::editor()->setUnquotedName('account')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('share')->setTypeName(Types::FLOAT)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('position'))->create(),
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('budget_weekly_build_share_account')->setUnquotedColumnNames('provider', 'account')->create(),
            )
            ->create();
    }
}
