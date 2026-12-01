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

final class Version20261130110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create handback_check_result, the gating check result of each checked head';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->checkResult()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('handback_check_result'));
    }

    private function checkResult(): Table
    {
        return Table::editor()
            ->setUnquotedName('handback_check_result')
            ->setColumns(
                Column::editor()->setUnquotedName('head')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('verdict')->setTypeName(Types::STRING)->setLength(32)->create(),
                Column::editor()->setUnquotedName('duration_ms')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('passed_gates')->setTypeName(Types::JSON)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('test_count')->setTypeName(Types::INTEGER)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('head'))->create(),
            )
            ->create();
    }
}
