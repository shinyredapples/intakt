<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep on build_slot when its claim was taken, and create build_finished_claim, the claims whose build ran';
    }

    // Nullable for good, because a free slot holds no claim, and a rollback keeps the database for the release before, which writes no claim time.
    public function up(Schema $schema): void
    {
        $claimedAt = Column::editor()->setUnquotedName('claimed_at')->setTypeName(Types::BIGINT)->setNotNull(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('build_slot'), addedColumns: [$claimedAt])) as $sql) {
            $this->addSql($sql);
        }

        foreach ($this->platform->getCreateTableSQL($this->finishedClaim()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('build_finished_claim'));
        $table = $schema->getTable('build_slot');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('claimed_at')])) as $sql) {
            $this->addSql($sql);
        }
    }

    private function finishedClaim(): Table
    {
        return Table::editor()
            ->setUnquotedName('build_finished_claim')
            ->setColumns(
                Column::editor()->setUnquotedName('claim')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('finished_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('claim'))->create(),
            )
            ->create();
    }
}
