<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214100000 extends AbstractMigration
{
    private const array COLUMNS = ['published_status_at', 'published_owner_findings_at'];

    public function getDescription(): string
    {
        return 'Keep the microseconds of the status time a review round was published with and of the time its owner findings were written with';
    }

    // Widened in place, because the release before writes whole seconds into the same columns and reads a fraction with its parser's fallback, so a rollback keeps working on it (docs/design/05-architecture/11-setup.md, item 9). Nothing on SQLite, which keeps the text as written.
    public function up(Schema $schema): void
    {
        foreach (self::COLUMNS as $column) {
            $this->widen($column, 'TIMESTAMP(6) WITHOUT TIME ZONE', 'DATETIME(6)');
        }
    }

    // Rounded to whole seconds, because the release before declares its columns without a fraction, and it reads the rounded time like one it wrote. Owner findings written apart from their status time are cleared first, because rounding can make the two times equal and the stale findings count again; the time stays, so the recovery leaves the row unknown, as after a rollback rewrite. On SQLite too, where the release before compares to the second.
    public function down(Schema $schema): void
    {
        $this->addSql('UPDATE review_round SET published_owner_findings = NULL WHERE published_owner_findings_at <> published_status_at');

        foreach (self::COLUMNS as $column) {
            $this->widen($column, 'TIMESTAMP(0) WITHOUT TIME ZONE', 'DATETIME');
        }
    }

    private function widen(string $column, string $onPostgreSql, string $onMySql): void
    {
        if ($this->platform instanceof PostgreSQLPlatform) {
            $this->addSql(sprintf('ALTER TABLE review_round ALTER %s TYPE %s', $column, $onPostgreSql));
        }

        if ($this->platform instanceof AbstractMySQLPlatform) {
            $this->addSql(sprintf('ALTER TABLE review_round MODIFY %s %s DEFAULT NULL', $column, $onMySql));
        }
    }
}
