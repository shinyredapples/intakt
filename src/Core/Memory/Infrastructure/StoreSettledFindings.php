<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Infrastructure;

use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFindings;
use Override;
use PDOException;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\StoreInterface;

final readonly class StoreSettledFindings implements SettledFindings
{
    public const string TABLE = 'project_memory';

    private const string NO_TABLE = 'no such table';

    public function __construct(
        private StoreInterface $store,
        private MemoryDocuments $documents,
    ) {
    }

    #[Override]
    public function of(string $project): array
    {
        try {
            return $this->byFile($this->storedOf($project));
        } catch (PDOException $failure) {
            return $this->nothingBeforeTheStoreIsSetUp($failure);
        }
    }

    /**
     * @return list<SettledEntry>
     */
    private function storedOf(string $project): array
    {
        $ofProject = $this->documents->settledOfProject($project);
        $entries = [];
        $collect = function (VectorDocumentInterface $document) use ($ofProject, &$entries): bool {
            if ($ofProject($document)) {
                $finding = $this->documents->toSettledFinding($document);
                $entries[] = new SettledEntry($this->documents->settledId($finding), $finding);
            }

            return false;
        };

        // The store has no plain listing and the owner must list while the embedding provider is down: the filter sees every stored document before any distance is measured and lets none through, so nothing is embedded or compared.
        iterator_to_array($this->store->query(new VectorQuery(new Vector([0.0])), ['filter' => $collect]), false);

        return $entries;
    }

    /**
     * @param list<SettledEntry> $entries
     *
     * @return list<SettledEntry>
     */
    private function byFile(array $entries): array
    {
        // Sorted by file, then text, because the store's own order would move entries around between two page loads.
        usort($entries, static fn (SettledEntry $one, SettledEntry $other): int => [$one->finding->code->file, $one->finding->text, $one->id] <=> [$other->finding->code->file, $other->finding->text, $other->id]);

        return $entries;
    }

    /**
     * @return list<SettledEntry>
     */
    private function nothingBeforeTheStoreIsSetUp(PDOException $failure): array
    {
        // Only the store's own missing table reads as an empty list, because a fresh install has none until something is indexed; a locked file or a view over another missing table must still fail loudly, and a page load must not create the table.
        if (1 !== preg_match('/'.self::NO_TABLE.': (?:main\.)?'.preg_quote(self::TABLE, '/').'(?!\w)/', $failure->getMessage())) {
            throw $failure;
        }

        return [];
    }
}
