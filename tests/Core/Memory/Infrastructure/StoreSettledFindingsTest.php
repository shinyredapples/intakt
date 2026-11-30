<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Memory\Infrastructure;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Memory\Contract\CodeSnapshot;
use Intakt\Core\Memory\Contract\MemoryEntry;
use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFinding;
use Intakt\Core\Memory\Infrastructure\MemoryDocuments;
use Intakt\Core\Memory\Infrastructure\StoreMemoryIndex;
use Intakt\Core\Memory\Infrastructure\StoreSettledFindings;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\AI\Store\InMemory\Store;
use Symfony\AI\Store\StoreInterface;
use Symfony\Component\HttpClient\Exception\TransportException;

#[CoversClass(StoreSettledFindings::class)]
#[CoversClass(SettledEntry::class)]
#[UsesClass(StoreMemoryIndex::class)]
#[UsesClass(MemoryDocuments::class)]
#[UsesClass(MemoryEntry::class)]
#[UsesClass(SettledFinding::class)]
#[UsesClass(CodeSnapshot::class)]
#[UsesClass(Paths::class)]
final class StoreSettledFindingsTest extends TestCase
{
    private StoreMemoryIndex $index;
    private StoreSettledFindings $settled;
    private bool $embeddingsDown = false;

    public function testEverySettledFindingOfTheProjectIsListedSortedByFile(): void
    {
        $this->index->settle($this->settledOn('alpha', 'src/Router.php'));
        $this->index->settle($this->settledOn('alpha', 'src/Db.php'));

        $files = array_map(static fn (SettledEntry $entry): string => $entry->finding->code->file, $this->settled->of('alpha'));

        self::assertSame(['src/Db.php', 'src/Router.php'], $files);
    }

    public function testAnotherProjectsSettledFindingsAndResolvedNotesAreNotListed(): void
    {
        $this->index->settle($this->settledOn('beta', 'src/Db.php'));
        $this->index->index(new MemoryEntry('alpha', 'Run the migration first.', new Paths('src/Db.php')));

        self::assertSame([], $this->settled->of('alpha'));
    }

    public function testAListedEntryCarriesTheIdItIsStoredUnder(): void
    {
        $finding = $this->settledOn('alpha', 'src/Db.php');
        $this->index->settle($finding);

        self::assertEquals([new SettledEntry(new MemoryDocuments()->settledId($finding), $finding)], $this->settled->of('alpha'));
    }

    public function testAForgottenEntryIsNoLongerListed(): void
    {
        $finding = $this->settledOn('alpha', 'src/Db.php');
        $this->index->settle($finding);

        $this->index->forget($finding);

        self::assertSame([], $this->settled->of('alpha'));
    }

    public function testTheListIsReadWhileTheEmbeddingProviderIsDown(): void
    {
        $this->index->settle($this->settledOn('alpha', 'src/Db.php'));

        $this->embeddingsDown = true;

        self::assertCount(1, $this->settled->of('alpha'));
    }

    public function testAStoreWhoseTableWasNeverCreatedListsNothing(): void
    {
        $settled = new StoreSettledFindings($this->storeFailingWith('SQLSTATE[HY000]: General error: 1 no such table: project_memory'), new MemoryDocuments());

        self::assertSame([], $settled->of('alpha'));
    }

    public function testAnotherFailureOfTheStoreIsNotReadAsAnEmptyList(): void
    {
        $settled = new StoreSettledFindings($this->storeFailingWith('SQLSTATE[HY000]: General error: 5 database is locked'), new MemoryDocuments());

        try {
            $settled->of('alpha');
            self::fail('A locked store was read as an empty list.');
        } catch (PDOException $failure) {
            self::assertStringContainsString('database is locked', $failure->getMessage());
        }
    }

    protected function setUp(): void
    {
        $store = new Store();
        $vectorizer = new Vectorizer(MockPlatformFactory::createPlatform(
            fn (Model $model, array|string|object $input): VectorResult => $this->embeddingsDown
                ? throw new TransportException('The embedding provider is down.') : new VectorResult(array_map(static fn (): Vector => new Vector([1.0, 0.0]), is_array($input) ? $input : [$input])),
        ), 'embedder');
        $documents = new MemoryDocuments();

        $this->index = new StoreMemoryIndex(new DocumentIndexer(new DocumentProcessor($vectorizer, $store)), $vectorizer, $store, $documents);
        $this->settled = new StoreSettledFindings($store, $documents);
    }

    private function storeFailingWith(string $message): StoreInterface
    {
        $store = self::createStub(StoreInterface::class);
        $store->method('query')->willThrowException(new PDOException($message));

        return $store;
    }

    private function settledOn(string $project, string $file): SettledFinding
    {
        return new SettledFinding($project, 'migrate() takes no lock.', 'Intentional: one writer.', new CodeSnapshot($file, '', 'hash-1'));
    }
}
