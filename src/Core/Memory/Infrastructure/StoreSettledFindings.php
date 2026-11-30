<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Infrastructure;

use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFindings;
use Override;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\StoreInterface;

final readonly class StoreSettledFindings implements SettledFindings
{
    public function __construct(
        private StoreInterface $store,
        private MemoryDocuments $documents,
    ) {
    }

    #[Override]
    public function of(string $project): array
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

        // The store has no plain listing, and the owner must see and delete entries while the embedding provider is down: its filter sees every stored document before any distance is measured, so it collects them and lets none through, and the placeholder vector is never compared or embedded.
        foreach ($this->store->query(new VectorQuery(new Vector([0.0])), ['filter' => $collect]) as $none) {
        }

        return $this->byFile($entries);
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
}
