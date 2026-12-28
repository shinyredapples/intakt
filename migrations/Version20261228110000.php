<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Copy each hand-off note to a row keyed by the digest of its project name, so names that differ only in case keep separate notes';
    }

    // Copied and not renamed, because the release before still reads its rows by the name after a rollback (docs/design/02-principles.md, add, don't move, on upgrade); digested in PHP, because SQLite has no SHA-256 function.
    public function up(Schema $schema): void
    {
        /** @var list<array{string, int|string, string, string, int|string}> $notes */
        $notes = $this->connection->fetchAllNumeric('SELECT project, task, note, conversation, run_number FROM memory_hand_off_note');

        foreach ($notes as [$project, $task, $note, $conversation, $runNumber]) {
            $this->addSql('INSERT INTO memory_hand_off_note (project, task, note, conversation, run_number) VALUES (?, ?, ?, ?, ?)', ['name-sha256/'.hash('sha256', $project), $task, $note, $conversation, $runNumber]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM memory_hand_off_note WHERE project LIKE 'name-sha256/%'");
    }
}
