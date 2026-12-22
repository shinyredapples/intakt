<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;

final readonly class KeptMysqlSchema
{
    // A database of its own, because a table beside the mapped ones would show up in every comparison of the schema with the mapping.
    private const string FINGERPRINTS = 'intakt_kept_schema';

    /**
     * @param list<string> $mapping
     */
    public function __construct(private Connection $connection, private array $mapping)
    {
    }

    // Read from the server, because a test may have altered a table, added a trigger or left a table behind, and only a rebuild undoes that.
    /**
     * @return array<string, string>
     */
    public function definitions(): array
    {
        $definitions = [];
        foreach ($this->connection->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name NOT IN ('reviewer_conversation', 'messenger_messages') ORDER BY table_name") as $table) {
            assert(is_string($table));
            $definition = $this->connection->fetchNumeric(sprintf('SHOW CREATE TABLE %s', $this->quoted($table)))[1] ?? null;
            assert(is_string($definition));
            $definitions[$table] = $definition;
        }

        return $definitions;
    }

    /**
     * @param array<string, string> $definitions
     */
    public function isTheOneLastBuilt(array $definitions): bool
    {
        $this->prepareFingerprints();

        return $this->connection->fetchOne(sprintf('SELECT fingerprint FROM %s.fingerprint WHERE name = DATABASE()', self::FINGERPRINTS)) === $this->fingerprint($definitions);
    }

    public function remember(): void
    {
        $this->prepareFingerprints();
        $this->connection->executeStatement(sprintf('REPLACE INTO %s.fingerprint VALUES (DATABASE(), ?)', self::FINGERPRINTS), [$this->fingerprint($this->definitions())]);
    }

    // Truncated, because a delete leaves marked rows whose gap locks the lock tests would meet; only tables a test used, because a truncate costs about as much as creating the table.
    /**
     * @param array<string, string> $definitions
     */
    public function emptyTables(array $definitions): void
    {
        $enforced = $this->connection->fetchOne('SELECT @@SESSION.foreign_key_checks');
        $this->connection->executeStatement('SET SESSION foreign_key_checks = 0');

        try {
            foreach ($this->usedTables($definitions) as $table) {
                $this->connection->executeStatement(sprintf('TRUNCATE TABLE %s', $this->quoted($table)));
            }
        } finally {
            $this->connection->executeStatement(sprintf('SET SESSION foreign_key_checks = %d', in_array($enforced, [1, '1'], true) ? 1 : 0));
        }
    }

    private function quoted(string $table): string
    {
        return $this->connection->getDatabasePlatform()->quoteSingleIdentifier($table);
    }

    private function prepareFingerprints(): void
    {
        $this->connection->executeStatement(sprintf('CREATE DATABASE IF NOT EXISTS %s', self::FINGERPRINTS));
        $this->connection->executeStatement(sprintf('CREATE TABLE IF NOT EXISTS %s.fingerprint (name VARCHAR(64) PRIMARY KEY, fingerprint CHAR(64) NOT NULL)', self::FINGERPRINTS));
    }

    /**
     * @param array<string, string> $definitions
     */
    private function fingerprint(array $definitions): string
    {
        $triggers = $this->connection->fetchAllNumeric('SELECT trigger_name, event_object_table, action_timing, event_manipulation, action_statement FROM information_schema.triggers WHERE trigger_schema = DATABASE() ORDER BY trigger_name');

        return hash('sha256', json_encode([$this->mapping, preg_replace('/ AUTO_INCREMENT=\d+/', '', $definitions), $triggers], JSON_THROW_ON_ERROR));
    }

    // Also the tables whose identity counter moved, because rows that were deleted or rolled back leave it where it was.
    /**
     * @param array<string, string> $definitions
     *
     * @return list<string>
     */
    private function usedTables(array $definitions): array
    {
        $counted = array_keys(array_filter($definitions, static fn (string $definition): bool => 1 === preg_match('/ AUTO_INCREMENT=\d+/', $definition)));
        $rowsIn = array_map(
            fn (string $table): string => sprintf('SELECT %s FROM DUAL WHERE EXISTS (SELECT 1 FROM %s)', $this->connection->quote($table), $this->quoted($table)),
            array_keys($definitions),
        );
        /** @var list<string> $filled */
        $filled = [] === $rowsIn ? [] : $this->connection->fetchFirstColumn(implode(' UNION ALL ', $rowsIn));

        return array_values(array_unique([...$counted, ...$filled]));
    }
}
