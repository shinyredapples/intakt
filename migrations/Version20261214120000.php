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

final class Version20261214120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create ledger_projection, how far each projection has applied the ledger, and dashboard_build_task, the current build state of each task';
    }

    // Empty and without a backfill, because the first read or build step after the upgrade applies every stored build step, and a rollback keeps both tables, which the release before neither reads nor writes (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        foreach ([$this->projectionPosition(), $this->buildTask()] as $table) {
            foreach ($this->platform->getCreateTableSQL($table) as $sql) {
                $this->addSql($sql);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('dashboard_build_task'));
        $this->addSql($this->platform->getDropTableSQL('ledger_projection'));
    }

    private function projectionPosition(): Table
    {
        return Table::editor()
            ->setUnquotedName('ledger_projection')
            ->setColumns(
                Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('position')->setTypeName(Types::BIGINT)->create(),
                Column::editor()->setUnquotedName('applied_rows')->setTypeName(Types::BIGINT)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('name'))->create(),
            )
            ->create();
    }

    private function buildTask(): Table
    {
        return Table::editor()
            ->setUnquotedName('dashboard_build_task')
            ->setColumns(
                Column::editor()->setUnquotedName('task_key')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('project')->setTypeName(Types::TEXT)->create(),
                Column::editor()->setUnquotedName('task')->setTypeName(Types::TEXT)->create(),
                Column::editor()->setUnquotedName('runs')->setTypeName(Types::TEXT)->create(),
                Column::editor()->setUnquotedName('in_flight')->setTypeName(Types::BOOLEAN)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('shown_first')->setTypeName(Types::BIGINT)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('shown_last')->setTypeName(Types::BIGINT)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('task_key'))->create(),
            )
            ->create();
    }
}
