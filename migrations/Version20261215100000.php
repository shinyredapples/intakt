<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215100000 extends AbstractMigration
{
    // The class name the build state's projection keeps its position under (Dashboard\Infrastructure\CurrentBuildState), written out because a migration stays as it ran.
    private const string BUILD_STATE = 'Intakt\Core\Dashboard\Infrastructure\CurrentBuildState';

    public function getDescription(): string
    {
        return 'Give the board\'s build state its position in ledger_projection before any build step is stored';
    }

    // At position 0, so the first catch-up or build step builds the state from every stored step. Before any step is stored, because on an engine with row locks an append that finds no position leaves the state alone and marks nothing, and a reader that checks no count would then miss its step if it commits below a position another reader applied meanwhile (#5085); with the position there, every append takes its lock.
    public function up(Schema $schema): void
    {
        if (false !== $this->connection->fetchOne('SELECT 1 FROM ledger_projection WHERE name = ?', [self::BUILD_STATE])) {
            return;
        }

        $this->addSql('INSERT INTO ledger_projection (name, position, applied_rows) VALUES (?, 0, 0)', [self::BUILD_STATE]);
    }

    // Only a position nothing applied yet, because one a catch-up moved holds the kept state's place, which the release before neither reads nor writes.
    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM ledger_projection WHERE name = ? AND position = 0', [self::BUILD_STATE]);
    }
}
