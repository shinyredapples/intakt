<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Keep whether main's boot failed only because a package download was refused, so main is booted again";
    }

    public function up(Schema $schema): void
    {
        $current = $this->current();
        // With a default, because a release before this one still inserts its rows without the column after a rollback.
        $this->alter($current, $current->edit()->addColumn(
            Column::editor()->setUnquotedName('download_refused')->setTypeName(Types::BOOLEAN)->setDefaultValue(false)->create(),
        )->create());
    }

    public function down(Schema $schema): void
    {
        $current = $this->current();
        $this->alter($current, $current->edit()->dropColumnByUnquotedName('download_refused')->create());
    }

    private function current(): Table
    {
        return $this->connection->createSchemaManager()->introspectTableByUnquotedName('watcher_boot_result');
    }

    private function alter(Table $from, Table $to): void
    {
        foreach ($this->platform->getAlterTableSQL($this->connection->createSchemaManager()->createComparator()->compareTables($from, $to)) as $sql) {
            $this->addSql($sql);
        }
    }
}
