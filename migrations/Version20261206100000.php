<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261206100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the wait of a task\'s head in flight on lane_task and mark the slot of an urgent build admitted past the review cap';
    }

    // Both added with a value every old row already means (no head in flight, no build past the cap), so the release before, which writes neither, still runs on this database after a rollback (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $tasks = $schema->getTable('lane_task');
        $wait = Column::editor()->setUnquotedName('head_wait')->setTypeName(Types::STRING)->setLength(16)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($tasks, addedColumns: [$wait])) as $sql) {
            $this->addSql($sql);
        }

        $slots = $schema->getTable('build_slot');
        $pastTheCap = Column::editor()->setUnquotedName('past_review_cap_task')->setTypeName(UuidType::NAME)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($slots, addedColumns: [$pastTheCap])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $tasks = $schema->getTable('lane_task');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($tasks, droppedColumns: [$tasks->getColumn('head_wait')])) as $sql) {
            $this->addSql($sql);
        }

        $slots = $schema->getTable('build_slot');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($slots, droppedColumns: [$slots->getColumn('past_review_cap_task')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
