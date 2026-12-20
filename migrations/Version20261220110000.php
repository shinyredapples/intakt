<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220110000 extends AbstractMigration
{
    private const string ROUND = 'review_round';
    private const array COLUMNS = ['publication_retry_at', 'publication_retries'];

    public function getDescription(): string
    {
        return 'Add the deadline and the count of a verdict publication retry to review_round';
    }

    // The deadline stays null for a round judged by the release before, because a null reads as due and the first pass then retries it (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        $deadline = Column::editor()->setUnquotedName(self::COLUMNS[0])->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create();
        $count = Column::editor()->setUnquotedName(self::COLUMNS[1])->setTypeName(Types::INTEGER)->setNotNull(true)->setDefaultValue(0)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable(self::ROUND), addedColumns: [$deadline, $count])) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $round = $schema->getTable(self::ROUND);

        foreach ($this->platform->getAlterTableSQL(new TableDiff($round, droppedColumns: array_map($round->getColumn(...), self::COLUMNS))) as $sql) {
            $this->addSql($sql);
        }
    }
}
