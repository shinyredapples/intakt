<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Leave a kept ledger state behind when a row is stored below its applied position';
    }

    // A reader checks a kept state by its newest row and counts nothing (#5085), so a row stored below the applied position by a writer that bypasses the ledger's listener would otherwise go unseen until a newer row of its kind arrives; the trigger marks the state behind in that writer's own transaction. Only SQLite gets it, as the append-only triggers (Version20261028120000): its rows take their positions in commit order, so an append through the ledger never lands below a kept state and the update changes nothing; on the other engines the listener marks a late append behind under the position's lock.
    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        $this->addSql('CREATE TRIGGER ledger_event_below_projection AFTER INSERT ON ledger_event BEGIN UPDATE ledger_projection SET applied_rows = -1 WHERE position > NEW.position; END');
    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        $this->addSql('DROP TRIGGER ledger_event_below_projection');
    }
}
