<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class Version20261206130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark the slot of an urgent build admitted past the review cap with its build start and the slot-less starts counted then, and keep the slot each build start went to';
    }

    // Both nullable, with a value every old row already means (no build past the cap, a start the release before recorded), so that release, which writes neither, still runs on this database after a rollback (docs/design/02-principles.md, Add, don't move).
    public function up(Schema $schema): void
    {
        $slots = $schema->getTable('build_slot');
        $mark = Column::editor()->setUnquotedName('past_review_cap_start')->setTypeName(UuidType::NAME)->setNotNull(false)->create();
        $slotlessStarts = Column::editor()->setUnquotedName('past_review_cap_slotless_starts')->setTypeName(Types::BIGINT)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($slots, addedColumns: [$mark, $slotlessStarts])) as $sql) {
            $this->addSql($sql);
        }

        $starts = $schema->getTable('build_start');
        $slot = Column::editor()->setUnquotedName('slot')->setTypeName(Types::BIGINT)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($starts, addedColumns: [$slot])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $slots = $schema->getTable('build_slot');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($slots, droppedColumns: [$slots->getColumn('past_review_cap_start'), $slots->getColumn('past_review_cap_slotless_starts')])) as $sql) {
            $this->addSql($sql);
        }

        $starts = $schema->getTable('build_start');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($starts, droppedColumns: [$starts->getColumn('slot')])) as $sql) {
            $this->addSql($sql);
        }
    }
}
