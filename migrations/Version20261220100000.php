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

final class Version20261220100000 extends AbstractMigration
{
    private const string RERUN = 'review_lane_ci_rerun';

    public function getDescription(): string
    {
        return 'Create review_lane_ci_rerun, the one automatic rerun of a head whose CI failed transiently';
    }

    // Empty, because a head of the release before was never rerun, so each head starts with its one rerun unspent (docs/design/02-principles.md, add, don't move, on upgrade).
    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->rerun()) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL(self::RERUN));
    }

    private function rerun(): Table
    {
        return Table::editor()
            ->setUnquotedName(self::RERUN)
            ->setColumns(
                Column::editor()->setUnquotedName('project')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('change_id')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('head')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('runs')->setTypeName(Types::JSON)->create(),
                Column::editor()->setUnquotedName('claimed_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('requested_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('project'), UnqualifiedName::unquoted('change_id'), UnqualifiedName::unquoted('head'))->create(),
            )
            ->create();
    }
}
