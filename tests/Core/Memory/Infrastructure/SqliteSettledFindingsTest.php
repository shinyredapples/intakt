<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Memory\Infrastructure;

use Intakt\Core\Memory\Contract\CodeSnapshot;
use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFinding;
use Intakt\Core\Memory\Infrastructure\MemoryDocuments;
use Intakt\Core\Memory\Infrastructure\StoreMemoryIndex;
use Intakt\Core\Memory\Infrastructure\StoreSettledFindings;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Bridge\Sqlite\Store;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\Component\HttpClient\Exception\TransportException;

#[Group('persistence')]
#[CoversClass(StoreSettledFindings::class)]
#[UsesClass(SettledEntry::class)]
#[UsesClass(StoreMemoryIndex::class)]
#[UsesClass(MemoryDocuments::class)]
#[UsesClass(SettledFinding::class)]
#[UsesClass(CodeSnapshot::class)]
final class SqliteSettledFindingsTest extends TestCase
{
    private string $file;
    private PDO $pdo;
    private Store $store;
    private bool $embeddingsDown = false;

    public function testAMissingMemoryTableListsNothingAndCreatesNoTable(): void
    {
        self::assertSame([], $this->settled()->of('alpha'));
        $tables = $this->pdo->query('SELECT name FROM sqlite_master');
        self::assertNotFalse($tables);
        self::assertSame([], $tables->fetchAll());
    }

    public function testAMemoryViewOverAMissingTableIsReportedAsAnError(): void
    {
        $this->pdo->exec(sprintf('CREATE VIEW %s AS SELECT * FROM missing_source', StoreSettledFindings::TABLE));

        try {
            $this->settled()->of('alpha');
            self::fail('A view over a missing table was read as an empty list.');
        } catch (PDOException $failure) {
            self::assertStringContainsString('no such table: main.missing_source', $failure->getMessage());
        }
    }

    public function testAMissingTableWithALongerNameIsReportedAsAnError(): void
    {
        $store = Store::fromPdo($this->pdo, StoreSettledFindings::TABLE.'_old');

        $this->expectException(PDOException::class);

        new StoreSettledFindings($store, new MemoryDocuments())->of('alpha');
    }

    public function testTheSqliteStoreListsSettledFindingsBeforeMeasuringAnyDistance(): void
    {
        $this->store->setup();
        $this->index()->settle(new SettledFinding('alpha', 'migrate() takes no lock.', 'Intentional: one writer.', new CodeSnapshot('src/Db.php', '', 'hash-1')));
        $this->embeddingsDown = true;

        // The listing's query vector has length zero, so a distance measured before the filter would divide by zero.
        self::assertCount(1, $this->settled()->of('alpha'));
    }

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'settled-memory-');
        $this->pdo = new PDO('sqlite:'.$this->file);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->store = Store::fromPdo($this->pdo, StoreSettledFindings::TABLE);
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    private function settled(): StoreSettledFindings
    {
        return new StoreSettledFindings($this->store, new MemoryDocuments());
    }

    private function index(): StoreMemoryIndex
    {
        $vectorizer = new Vectorizer(MockPlatformFactory::createPlatform(
            fn (Model $model, array|string|object $input): VectorResult => $this->embeddingsDown
                ? throw new TransportException('The embedding provider is down.') : new VectorResult(array_map(static fn (): Vector => new Vector([1.0, 0.0]), is_array($input) ? $input : [$input])),
        ), 'embedder');

        return new StoreMemoryIndex(new DocumentIndexer(new DocumentProcessor($vectorizer, $this->store)), $vectorizer, $this->store, new MemoryDocuments());
    }
}
