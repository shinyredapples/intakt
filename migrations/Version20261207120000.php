<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep on review_lane_head when a head was first seen without CI runs, read, nudged and handed over, and the last look that saw a CI run';
    }

    // The times are nullable for good, because a head whose CI started has none of them, and the run-seen look defaults to 0, so a rollback keeps the database for the release before, which writes none of them (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');
        $added = array_map(
            static fn (string $name): Column => Column::editor()->setUnquotedName($name)->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
            ['no_runs_since', 'ci_read_at', 'ci_nudged_at', 'handed_over_at'],
        );
        $added[] = Column::editor()->setUnquotedName('run_seen_look')->setTypeName(Types::INTEGER)->setDefaultValue(0)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, addedColumns: $added)) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('no_runs_since'), $table->getColumn('ci_read_at'), $table->getColumn('ci_nudged_at'), $table->getColumn('handed_over_at'), $table->getColumn('run_seen_look')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
