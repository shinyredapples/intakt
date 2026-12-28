<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227090000 extends AbstractMigration
{
    private const string SEEN = 'watcher_seen_change';
    private const string LISTED_AT = 'listed_at';
    private const string OWNER_READ = 'owner_read_updated_at';

    public function getDescription(): string
    {
        return 'Record on watcher_seen_change when its newest listing began and the update time at which the owner decision on its head was read, so a hand-over to landing knows what the watcher read';
    }

    // Nullable, because the release before never writes them (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $listedAt = Column::editor()->setUnquotedName(self::LISTED_AT)->setTypeName(Types::STRING)->setLength(26)->setNotNull(false)->create();
        $ownerRead = Column::editor()->setUnquotedName(self::OWNER_READ)->setTypeName(Types::STRING)->setLength(26)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::SEEN), addedColumns: [$listedAt, $ownerRead])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $seen = $schema->getTable(self::SEEN);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($seen, droppedColumns: [$seen->getColumn(self::LISTED_AT), $seen->getColumn(self::OWNER_READ)])) as $sql) {
            $this->addSql($sql);
        }
    }
}
