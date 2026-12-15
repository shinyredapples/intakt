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

final class Version20261215161000 extends AbstractMigration
{
    private const string STATUS = 'watcher_cancelled_status';
    private const array CAUSES = ['watcher_started_round' => 'withdrawal_cause', 'review_round' => 'stale_cause'];

    public function getDescription(): string
    {
        return 'Create watcher_cancelled_status, the head whose cancelled intakt/review status the forge took, and add the cause of a withdrawal to watcher_started_round and review_round';
    }

    // Empty and null, because a cancelled head without a row gets its status on its next read, and a withdrawal without a cause reads as a failed check, as it said before (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->cancelledStatus()) as $sql) {
            $this->addSql($sql);
        }

        foreach (self::CAUSES as $table => $column) {
            foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable($table), addedColumns: [$this->causeColumn($column)])) as $sql) {
                $this->addSql($sql);
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::CAUSES as $table => $column) {
            $altered = $schema->getTable($table);

            foreach ($this->platform->getAlterTableSQL(new TableDiff($altered, droppedColumns: [$altered->getColumn($column)])) as $sql) {
                $this->addSql($sql);
            }
        }

        $this->addSql($this->platform->getDropTableSQL(self::STATUS));
    }

    private function cancelledStatus(): Table
    {
        return Table::editor()
            ->setUnquotedName(self::STATUS)
            ->setColumns(
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('change_ref')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('head')->setTypeName(Types::STRING)->setLength(64)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('change_ref'), UnqualifiedName::unquoted('project'))->create(),
            )
            ->create();
    }

    private function causeColumn(string $name): Column
    {
        return Column::editor()->setUnquotedName($name)->setTypeName(Types::STRING)->setLength(32)->setNotNull(false)->create();
    }
}
