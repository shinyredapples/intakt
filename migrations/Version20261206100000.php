<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add when a head first waited for CI, which commit was nudged and when, and which was handed over to watcher_pending_head';
    }

    public function up(Schema $schema): void
    {
        $columns = [
            Column::editor()->setUnquotedName('pending_since')->setTypeName(Types::STRING)->setLength(26)->setDefaultValue('')->create(),
            Column::editor()->setUnquotedName('nudged_head')->setTypeName(Types::STRING)->setLength(64)->setDefaultValue('')->create(),
            Column::editor()->setUnquotedName('nudged_at')->setTypeName(Types::STRING)->setLength(26)->setDefaultValue('')->create(),
            Column::editor()->setUnquotedName('handed_over_head')->setTypeName(Types::STRING)->setLength(64)->setDefaultValue('')->create(),
        ];

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('watcher_pending_head'), addedColumns: $columns)) as $sql) {
            $this->addSql($sql);
        }

        // Filled from the read-again time, because a head queued before this release has no better record of when it began to wait; that time can lie up to one read interval (60 s) after the real start, so such a head is admitted by age up to a minute late.
        $this->addSql('UPDATE watcher_pending_head SET pending_since = read_again_at');
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('watcher_pending_head');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('pending_since'), $table->getColumn('nudged_head'), $table->getColumn('nudged_at'), $table->getColumn('handed_over_head')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
