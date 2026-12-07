<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206100000 extends AbstractMigration
{
    private const string INDEX = 'ledger_event_kind_position';

    public function getDescription(): string
    {
        return 'Index ledger events by kind and position so the newest row of one kind is read without sorting the rows of that kind';
    }

    // Only the index, because the schema diff rebuilds an SQLite table to alter it, which drops the append-only triggers.
    public function up(Schema $schema): void
    {
        $this->addSql($this->platform->getCreateIndexSQL(Index::editor()->setUnquotedName(self::INDEX)->setUnquotedColumnNames('kind', 'position')->create(), 'ledger_event'));
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropIndexSQL(self::INDEX, 'ledger_event'));
    }
}
