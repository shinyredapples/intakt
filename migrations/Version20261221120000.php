<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221120000 extends AbstractMigration
{
    private const string GREEN_SINCE = 'green_since';
    private const string GREEN_HEAD = 'green_head';

    public function getDescription(): string
    {
        return 'Add the first moment the watcher read a listed head green, and that head, to watcher_seen_change, so the status can list green heads still without a verdict';
    }

    // Empty for every head listed before, because the moment was never recorded; each gets one at its next green CI read.
    public function up(Schema $schema): void
    {
        $since = Column::editor()->setUnquotedName(self::GREEN_SINCE)->setTypeName(Types::STRING)->setLength(26)->setNotNull(false)->create();
        $head = Column::editor()->setUnquotedName(self::GREEN_HEAD)->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('watcher_seen_change'), addedColumns: [$since, $head])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('watcher_seen_change');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn(self::GREEN_SINCE), $table->getColumn(self::GREEN_HEAD)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
