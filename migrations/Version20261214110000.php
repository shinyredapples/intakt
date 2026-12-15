<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Uid\Uuid;

final class Version20261214110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add to watcher_started_round whether the round has ended, so it no longer holds a review slot';
    }

    // Only a round whose verdict the release before recorded is marked ended, because a round still running at the update must keep its slot or more rounds than the slots would run; a round that release ended otherwise (a close, a hand-over, a judging failed for good) is freed when it stalls at its wait ceiling.
    public function up(Schema $schema): void
    {
        $column = Column::editor()->setUnquotedName('round_ended')->setTypeName(Types::BOOLEAN)->setDefaultValue(false)->create();

        foreach ($this->platform->getAlterTableSQL(new TableDiff($schema->getTable('watcher_started_round'), addedColumns: [$column])) as $sql) {
            $this->addSql($sql);
        }

        foreach (array_chunk($this->judgedRounds(), 500) as $rounds) {
            $this->addSql(
                'UPDATE watcher_started_round SET round_ended = ? WHERE round_id IN ('.implode(', ', array_fill(0, count($rounds), '?')).')',
                [true, ...$rounds],
                [ParameterType::BOOLEAN, ...array_fill(0, count($rounds), ParameterType::STRING)],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('watcher_started_round');

        foreach ($this->platform->getAlterTableSQL(new TableDiff($table, droppedColumns: [$table->getColumn('round_ended')])) as $sql) {
            $this->addSql($sql);
        }
    }

    // Read through Symfony's UUID, because the review round id is binary on SQLite and native on PostgreSQL, while the watcher stores its text form.
    /**
     * @return list<string>
     */
    private function judgedRounds(): array
    {
        $judged = $this->connection->fetchFirstColumn('SELECT id FROM review_round WHERE state = ?', ['judged']);

        $rounds = [];

        foreach ($judged as $id) {
            if (is_string($id)) {
                $rounds[] = Uuid::fromString($id)->toRfc4122();
            }
        }

        return $rounds;
    }
}
