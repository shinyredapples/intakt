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

final class Version20261227210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create github_open_findings_write, the description each open findings section replaced and a digest of the one it left';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->openFindingsWrite()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('github_open_findings_write'));
    }

    private function openFindingsWrite(): Table
    {
        return Table::editor()
            ->setUnquotedName('github_open_findings_write')
            ->setColumns(
                Column::editor()->setUnquotedName('token')->setTypeName(Types::STRING)->setLength(128)->create(),
                Column::editor()->setUnquotedName('description_before')->setTypeName(Types::TEXT)->create(),
                Column::editor()->setUnquotedName('written_digest')->setTypeName(Types::STRING)->setLength(64)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('token'))->create(),
            )
            ->create();
    }
}
