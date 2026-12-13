<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep beside the ledger the build step that shows each task, so the board does not read the steps behind it';
    }

    // Created with only the mark at 0 and filled by no rule here: every stored step lies after the mark, so the board reads them all until the first append of a step keeps every task, and a later change of the rule cannot change what this migration wrote.
    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->currentBuildStep()) as $sql) {
            $this->addSql($sql);
        }

        $this->addSql('INSERT INTO ledger_current_build_step (task_key, position) VALUES (?, ?)', ['', 0]);
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('ledger_current_build_step'));
    }

    private function currentBuildStep(): Table
    {
        return Table::editor()
            ->setUnquotedName('ledger_current_build_step')
            ->setColumns(
                Column::editor()->setUnquotedName('task_key')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('position')->setTypeName(Types::INTEGER)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('task_key'))->create())
            ->create();
    }
}
