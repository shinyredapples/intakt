<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223120000 extends AbstractMigration
{
    private const string ATTEMPT = 'landing_attempt';
    private const string SLOT = 'landing_slot';
    private const string MERGED_MAIN = 'merged_main';

    public function getDescription(): string
    {
        return 'Create landing_attempt, the pushes of an approved head to main, and add the main commit a landing turn merged to landing_slot';
    }

    // A new table and a nullable column, because the release before reads and writes neither, so a rollback keeps them unread (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $mergedMain = Column::editor()->setUnquotedName(self::MERGED_MAIN)->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create();

        foreach ([...$this->platform->getCreateTableSQL($this->landingAttempt()), ...$this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::SLOT), addedColumns: [$mergedMain]))] as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $slot = $schema->getTable(self::SLOT);

        foreach ([$this->platform->getDropTableSQL(self::ATTEMPT), ...$this->platform->getAlterTableSQL(new TableDiff($slot, droppedColumns: [$slot->getColumn(self::MERGED_MAIN)]))] as $sql) {
            $this->addSql($sql);
        }
    }

    private function landingAttempt(): Table
    {
        return Table::editor()
            ->setUnquotedName(self::ATTEMPT)
            ->setColumns(
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('change_id')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('head')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('main_commit')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('branch')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('main_branch')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('identity')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('turn')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('recorded_at')->setTypeName('utc_datetime_immutable')->create(),
                Column::editor()->setUnquotedName('outcome')->setTypeName(Types::STRING)->setLength(32)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('settled_at')->setTypeName('utc_datetime_immutable')->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('finished_at')->setTypeName('utc_datetime_immutable')->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('task_done_at')->setTypeName('utc_datetime_immutable')->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('branch_decision')->setTypeName(Types::STRING)->setLength(16)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('project'), UnqualifiedName::unquoted('change_id'), UnqualifiedName::unquoted('head'), UnqualifiedName::unquoted('main_commit'))->create(),
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('landing_attempt_turn')->setUnquotedColumnNames('project', 'turn')->create(),
            )
            ->create();
    }
}
