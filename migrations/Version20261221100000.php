<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221100000 extends AbstractMigration
{
    private const string BOOT_FAILURE = 'boot_failure';

    public function getDescription(): string
    {
        return 'Add the reason of a failed boot the watcher handed back to review_lane_head, so the Maintainer reads it with the parked head';
    }

    // Empty for every head queued before, because none was handed back with a reason; such a head stays parked until a push, as before.
    public function up(Schema $schema): void
    {
        $reason = Column::editor()->setUnquotedName(self::BOOT_FAILURE)->setTypeName(Types::TEXT)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('review_lane_head'), addedColumns: [$reason])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('review_lane_head');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn(self::BOOT_FAILURE)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
