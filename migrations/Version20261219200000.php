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

final class Version20261219200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create landing_slot, one landing slot per project, and landing_head, the heads ready to land';
    }

    // New tables only, because the release before reads neither, so a rollback keeps them unread (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        foreach ([$this->landingSlot(), $this->landingHead()] as $table) {
            foreach ($this->platform->getCreateTableSQL($table) as $sql) {
                $this->addSql($sql);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('landing_head'));
        $this->addSql($this->platform->getDropTableSQL('landing_slot'));
    }

    private function landingSlot(): Table
    {
        return Table::editor()
            ->setUnquotedName('landing_slot')
            ->setColumns(
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('change_id')->setTypeName(Types::STRING)->setLength(255)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('head')->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('taken_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('job_started_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('turn')->setTypeName(Types::INTEGER)->setDefaultValue(0)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('project'))->create(),
            )
            ->create();
    }

    private function landingHead(): Table
    {
        return Table::editor()
            ->setUnquotedName('landing_head')
            ->setColumns(
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('change_id')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('head')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('ready_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('project'), UnqualifiedName::unquoted('change_id'))->create(),
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('landing_head_ready')->setUnquotedColumnNames('project', 'ready_at')->create(),
            )
            ->create();
    }
}
