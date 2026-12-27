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

final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the hand-off note of a task whose build stopped at a vendor limit, for the account that continues it';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->notes()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('memory_hand_off_note'));
    }

    private function notes(): Table
    {
        return Table::editor()
            ->setUnquotedName('memory_hand_off_note')
            ->setColumns(
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('task')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('note')->setTypeName(Types::JSON)->create(),
                Column::editor()->setUnquotedName('conversation')->setTypeName(Types::STRING)->setLength(36)->create(),
                Column::editor()->setUnquotedName('run_number')->setTypeName(Types::INTEGER)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('project'), UnqualifiedName::unquoted('task'))->create(),
            )
            ->create();
    }
}
