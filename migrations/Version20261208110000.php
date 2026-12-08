<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the table of the owner\'s expiring ceiling overrides';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->ceilingOverride()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('budget_ceiling_override'));
    }

    // Built from DBAL's schema objects, so each platform writes its own types and quoting; the window column avoids the reserved word WINDOW.
    private function ceilingOverride(): Table
    {
        return Table::editor()
            ->setUnquotedName('budget_ceiling_override')
            ->setColumns(
                Column::editor()->setUnquotedName('position')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('provider')->setTypeName(Types::STRING)->setLength(32)->create(),
                Column::editor()->setUnquotedName('account')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('usage_window')->setTypeName(Types::STRING)->setLength(16)->create(),
                Column::editor()->setUnquotedName('ceiling')->setTypeName(Types::FLOAT)->create(),
                Column::editor()->setUnquotedName('until')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('position'))->create(),
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('budget_ceiling_override_scope')->setUnquotedColumnNames('provider', 'account', 'usage_window')->create(),
            )
            ->create();
    }
}
