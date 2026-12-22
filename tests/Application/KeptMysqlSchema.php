<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final readonly class KeptMysqlSchema
{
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
        foreach ($this->connection->fetchFirstColumn('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name NOT IN (?) ORDER BY table_name', [EmptyDatabase::UNMAPPED_TABLES], [ArrayParameterType::STRING]) as $table) {
            assert(is_string($table));
            $definition = $this->connection->fetchNumeric(sprintf('SHOW CREATE TABLE %s', $this->quoted($table)))[1] ?? null;
            assert(is_string($definition));
            $definitions[$table] = $definition;
        }

        return $definitions;
    }

    // A file that is missing, unreadable or left by another server only costs a rebuild, because it is compared with what the server holds now.
    /**
     * @param array<string, string> $definitions
     */
    public function isTheOneLastBuilt(array $definitions): bool
    {
        try {
            return new Filesystem()->readFile($this->fingerprintFile()) === $this->fingerprint($definitions);
        } catch (IOException) {
            return false;
        }
    }

    public function remember(): void
    {
        try {
            new Filesystem()->dumpFile($this->fingerprintFile(), $this->fingerprint($this->definitions()));
        } catch (IOException) {
            // Not a failed test, because a fingerprint that was not written only makes the next reset rebuild.
        }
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

    // A file and not a table, because an account may have rights on its test database only and a table there would show up in every comparison of the schema with the mapping.
    private function fingerprintFile(): string
    {
        $database = $this->connection->fetchNumeric('SELECT @@hostname, @@port, DATABASE()');

        return sprintf('%s/intakt-kept-schema-%s', sys_get_temp_dir(), hash('sha256', json_encode($database, JSON_THROW_ON_ERROR)));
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
