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
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create build_start, one row for each build a slot starts, counted against the weekly shares';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->buildStart()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('build_start'));
    }

    private function buildStart(): Table
    {
        return Table::editor()
            ->setUnquotedName('build_start')
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(UuidType::NAME)->create(),
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('started_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('id'))->create(),
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('build_start_started_at')->setUnquotedColumnNames('started_at')->create(),
            )
            ->create();
    }
}
