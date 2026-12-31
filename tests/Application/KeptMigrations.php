<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Intakt\Tests\Support\FolderOfThisProcess;
use Symfony\Component\Filesystem\Filesystem;

// What the migrations left on a database server: the schema by its fingerprint and every row by its values. Kept for one test process, because running all migrations took about four seconds per test there.
final readonly class KeptMigrations
{
    private const string FILE = '/server.json';
    // The migrations create the unmapped tables too, so a test that changed one asks for the migrations again. No table has an empty name.
    private const array NONE_LEFT_OUT = [''];

    private KeptSchema $schema;
    private FolderOfThisProcess $folder;

    public function __construct(private Connection $connection)
    {
        $this->schema = EmptyDatabase::keptSchema($connection, self::NONE_LEFT_OUT);
        $this->folder = FolderOfThisProcess::named('kept-migrations');
    }

    // False after a test that built or changed the schema, because only running the migrations again undoes that.
    public function restored(): bool
    {
        $kept = $this->kept();
        $definitions = $this->schema->definitions();

        if (null === $kept || $kept['schema'] !== $this->schema->fingerprint($definitions)) {
            return false;
        }

        $this->schema->emptyTables($definitions);
        $this->connection->transactional(static function (Connection $connection) use ($kept): void {
            foreach ($kept['rows'] as $table => $rows) {
                foreach ($rows as $row) {
                    $connection->insert($table, $row);
                }
            }
        });

        return true;
    }

    public function remember(): void
    {
        $definitions = $this->schema->definitions();
        $rows = [];
        foreach (array_keys($definitions) as $table) {
            $rows[$table] = $this->connection->fetchAllAssociative(sprintf('SELECT * FROM %s', $this->connection->getDatabasePlatform()->quoteSingleIdentifier($table)));
        }

        if (!$this->folder->exists()) {
            $this->folder->removeAtTheEnd();
        }
        new Filesystem()->dumpFile($this->folder->path.self::FILE, json_encode(['schema' => $this->schema->fingerprint($definitions), 'rows' => $rows], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{schema: string, rows: array<string, list<array<string, mixed>>>}|null
     */
    private function kept(): ?array
    {
        if (!is_file($this->folder->path.self::FILE)) {
            return null;
        }

        /** @var array{schema: string, rows: array<string, list<array<string, mixed>>>} $kept */
        $kept = json_decode(new Filesystem()->readFile($this->folder->path.self::FILE), true, 512, JSON_THROW_ON_ERROR);

        return $kept;
    }
}
