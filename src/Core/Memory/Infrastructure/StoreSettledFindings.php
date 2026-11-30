<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Infrastructure;

use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFindings;
use Override;
use Symfony\AI\Store\Retriever;

final readonly class StoreSettledFindings implements SettledFindings
{
    // The store has no plain listing, so a query with no item limit returns every document the filter lets through; this text only ranks them.
    private const string SEARCH_TEXT = 'settled';

    public function __construct(
        private Retriever $retriever,
        private MemoryDocuments $documents,
    ) {
    }

    #[Override]
    public function of(string $project): array
    {
        $entries = [];

        foreach ($this->retriever->retrieve(self::SEARCH_TEXT, ['filter' => $this->documents->settledOfProject($project)]) as $document) {
            $finding = $this->documents->toSettledFinding($document);
            $entries[] = new SettledEntry($this->documents->settledId($finding), $finding);
        }

        return $this->byFile($entries);
    }

    // Sorted by file, then text, because the store's similarity order would move entries around between two page loads.
    /**
     * @param list<SettledEntry> $entries
     *
     * @return list<SettledEntry>
     */
    private function byFile(array $entries): array
    {
        usort($entries, static fn (SettledEntry $one, SettledEntry $other): int => [$one->finding->code->file, $one->finding->text, $one->id] <=> [$other->finding->code->file, $other->finding->text, $other->id]);

        return $entries;
    }
}
