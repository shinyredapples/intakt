<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223100000 extends AbstractMigration
{
    private const string SEEN = 'watcher_seen_change';
    private const string SENT_BACK = 'sent_back_head';

    public function getDescription(): string
    {
        return 'Record the merge of main last sent back to review beside each seen pull request';
    }

    // Nullable, because the release before never writes it (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $sentBack = Column::editor()->setUnquotedName(self::SENT_BACK)->setTypeName(Types::STRING)->setLength(64)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::SEEN), addedColumns: [$sentBack])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $seen = $schema->getTable(self::SEEN);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($seen, droppedColumns: [$seen->getColumn(self::SENT_BACK)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
