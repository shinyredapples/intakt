<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Intakt\Core\Dashboard\Domain\CurrentBuildTask;

final class Version20261216210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index the board\'s kept build tasks by their shown fields so the board finds the shown tasks without reading their runs';
    }

    // Only the index, because the schema diff rebuilds an SQLite table to alter it. The runs of a task grow with its history and stand before the shown fields in each row, so a scan of the table reads them all (#5085).
    public function up(Schema $schema): void
    {
        $this->addSql($this->platform->getCreateIndexSQL(Index::editor()->setUnquotedName(CurrentBuildTask::SHOWN_INDEX)->setUnquotedColumnNames('in_flight', 'shown_first', 'shown_last', 'task_key')->create(), CurrentBuildTask::TABLE));
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropIndexSQL(CurrentBuildTask::SHOWN_INDEX, CurrentBuildTask::TABLE));
    }
}
