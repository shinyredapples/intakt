<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class KeptPostgresqlSchema implements KeptSchema
{
    // One query for every table, because it runs before each test. format() and not concat_ws(), because that skips a null, so two different columns could read the same. With the internal triggers, because they enforce the foreign keys and a test can disable them; by their function, because their names hold object ids that differ in an equal schema.
    private const string TABLES = <<<'SQL'
        SELECT c.relname, format(E'%s %s %s\n%s\n%s\n%s\n%s', c.relkind, c.relpersistence, obj_description(c.oid, 'pg_class'),
            (SELECT string_agg(format('%I %s null:%s identity:%s generated:%s collation:%s default:%s comment:%s', a.attname, format_type(a.atttypid, a.atttypmod), NOT a.attnotnull, a.attidentity, a.attgenerated, a.attcollation, pg_get_expr(d.adbin, d.adrelid), col_description(c.oid, a.attnum)), E'\n' ORDER BY a.attnum)
                FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped),
            (SELECT string_agg(pg_get_indexdef(i.indexrelid), E'\n' ORDER BY pg_get_indexdef(i.indexrelid)) FROM pg_index i WHERE i.indrelid = c.oid),
            (SELECT string_agg(format('%I %s', k.conname, pg_get_constraintdef(k.oid)), E'\n' ORDER BY k.conname) FROM pg_constraint k WHERE k.conrelid = c.oid),
            (SELECT string_agg(format('%s %s', t.tgenabled, CASE WHEN t.tgisinternal THEN t.tgfoid::regproc::text ELSE pg_get_triggerdef(t.oid) END), E'\n' ORDER BY format('%s %s', t.tgenabled, CASE WHEN t.tgisinternal THEN t.tgfoid::regproc::text ELSE pg_get_triggerdef(t.oid) END)) FROM pg_trigger t WHERE t.tgrelid = c.oid))
        FROM pg_class c
        WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind IN ('r', 'p') AND c.relname NOT IN (?)
        ORDER BY c.relname
        SQL;

    // Without the sequence of an unmapped table, because the reset drops it with its table.
    private const string OTHER_RELATIONS = <<<'SQL'
        SELECT c.relname, c.relkind, s.seqtypid, s.seqstart, s.seqincrement, s.seqmin, s.seqmax, s.seqcache, s.seqcycle
        FROM pg_class c LEFT JOIN pg_sequence s ON s.seqrelid = c.oid
        WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind IN ('S', 'v', 'm', 'f') AND NOT EXISTS (
            SELECT 1 FROM pg_depend o JOIN pg_class owner ON owner.oid = o.refobjid
            WHERE o.classid = 'pg_class'::regclass AND o.refclassid = 'pg_class'::regclass AND o.objid = c.oid AND o.deptype IN ('a', 'i') AND owner.relname IN (?))
        ORDER BY c.relname
        SQL;

    // Every sequence, because one that a test restarted at another number and never used reads like an untouched one in the catalog.
    private const string RESTART_SEQUENCES = <<<'SQL'
        SELECT setval(c.oid::regclass, s.seqstart, false)
        FROM pg_sequence s JOIN pg_class c ON c.oid = s.seqrelid
        WHERE c.relnamespace = current_schema()::regnamespace
        SQL;

    // By the size of its file, because a stored row takes at least one page and a truncate leaves none, while planning a query that asks every table for a row took a quarter of each reset.
    private const string FILLED_TABLES = <<<'SQL'
        SELECT c.relname FROM pg_class c
        WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind = 'r' AND c.relname IN (?) AND pg_relation_size(c.oid) > 0
        ORDER BY c.relname
        SQL;

    /**
     * @param list<string> $leftOut
     */
    public function __construct(private Connection $connection, private array $leftOut = EmptyDatabase::UNMAPPED_TABLES)
    {
    }

    /**
     * @return array<string, string>
     */
    public function definitions(): array
    {
        /** @var array<string, string> $definitions */
        $definitions = $this->connection->fetchAllKeyValue(self::TABLES, [$this->leftOut], [ArrayParameterType::STRING]);

        return $definitions;
    }

    /**
     * @param array<string, string> $definitions
     */
    public function isTheOneLastBuilt(array $definitions): bool
    {
        return $this->file()->holds($this->fingerprint($definitions));
    }

    public function remember(): void
    {
        $this->file()->write($this->fingerprint($this->definitions()));
    }

    // Truncated, because the marked rows of a delete stay in the table until a vacuum, so the tables would grow over the run; only tables a test used, because a truncate gives each table and index a new file.
    /**
     * @param array<string, string> $definitions
     */
    public function emptyTables(array $definitions): void
    {
        $used = $this->filledTables(array_keys($definitions));
        if ([] !== $used) {
            // Cascading, because the server refuses to truncate a table that an unlisted one references, even when that one is empty. It may reach another schema of the test database, whose tables a rebuild drops too.
            $this->connection->executeStatement(sprintf('TRUNCATE TABLE %s CASCADE', implode(', ', array_map($this->quoted(...), $used))));
        }

        $this->connection->fetchFirstColumn(self::RESTART_SEQUENCES);
    }

    private function file(): SchemaFingerprintFile
    {
        return new SchemaFingerprintFile($this->connection->fetchNumeric('SELECT inet_server_addr(), inet_server_port(), current_database(), current_schema()'));
    }

    /**
     * @param array<string, string> $definitions
     */
    public function fingerprint(array $definitions): string
    {
        $others = $this->connection->fetchAllNumeric(self::OTHER_RELATIONS, [$this->leftOut], [ArrayParameterType::STRING]);

        return hash('sha256', json_encode([$definitions, $others], JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<string> $tables
     *
     * @return list<string>
     */
    private function filledTables(array $tables): array
    {
        /** @var list<string> $filled */
        $filled = $this->connection->fetchFirstColumn(self::FILLED_TABLES, [$tables], [ArrayParameterType::STRING]);

        return $filled;
    }

    private function quoted(string $table): string
    {
        return $this->connection->getDatabasePlatform()->quoteSingleIdentifier($table);
    }
}
