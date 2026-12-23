<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

use Intakt\Plugin\Forge\Contract\CommitId;

// What Intakt's own audit recorded about one commit of main, with the moment kept as the record's text, because it is only compared with other records.
final readonly class AdvisoryFinding
{
    /**
     * @param non-empty-list<Advisory> $advisories
     */
    public function __construct(
        public string $project,
        public CommitId $main,
        public string $failedAt,
        public array $advisories,
    ) {
    }

    // Of the ids alone, sorted and each once, because the same advisories stay one finding in any order; as JSON, so no id can run into the next.
    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->ids(), JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return $this->sortedOnce(array_map(static fn (Advisory $advisory): string => $advisory->id, $this->advisories));
    }

    /**
     * @return list<string>
     */
    public function packages(): array
    {
        return $this->sortedOnce(array_map(static fn (Advisory $advisory): string => $advisory->package, $this->advisories));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function sortedOnce(array $names): array
    {
        $once = array_unique($names);
        sort($once, SORT_STRING);

        return $once;
    }
}
