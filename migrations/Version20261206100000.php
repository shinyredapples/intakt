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
        return 'Keep the wait of a task\'s head in flight on lane_task, mark the claim of an urgent build admitted past the review cap on build_slot, and name the slot of each build_start';
    }

    // All added with a value every old row already means (no head in flight, no build past the cap, a start whose slot is not known), so the release before, which writes none of them, still runs on this database after a rollback (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $this->addColumn($schema, 'lane_task', Column::editor()->setUnquotedName('head_wait')->setTypeName(Types::STRING)->setLength(16)->setNotNull(false)->create());
        $this->addColumn($schema, 'build_slot', Column::editor()->setUnquotedName('past_review_cap_claim')->setTypeName(UuidType::NAME)->setNotNull(false)->create());
        $this->addColumn($schema, 'build_start', Column::editor()->setUnquotedName('slot')->setTypeName(Types::BIGINT)->setNotNull(false)->create());
    }

    public function down(Schema $schema): void
    {
        $this->dropColumn($schema, 'lane_task', 'head_wait');
        $this->dropColumn($schema, 'build_slot', 'past_review_cap_claim');
        $this->dropColumn($schema, 'build_start', 'slot');
    }

    private function addColumn(Schema $schema, string $table, Column $column): void
    {
        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable($table), addedColumns: [$column])) as $sql) {
            $this->addSql($sql);
        }
    }

    private function dropColumn(Schema $schema, string $table, string $column): void
    {
        $existing = $schema->getTable($table);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($existing, droppedColumns: [$existing->getColumn($column)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
