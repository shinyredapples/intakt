<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use Intakt\Core\Ledger\Contract\RecordedEvents;
use Symfony\Component\Uid\Uuid;

final readonly class History
{
    // The last event read is kept from the one pass over the ledger, because the page resumes its live updates after it and a second read could already hold a newer row.
    /**
     * @param list<HistoryRow> $rows
     */
    private function __construct(
        public array $rows,
        public ?Uuid $lastRead,
    ) {
    }

    // The ledger reads oldest first and appends in order, so reversing keeps events of one second in their append order, newest last appended first.
    public static function of(RecordedEvents $events): self
    {
        $rows = [];
        $lastRead = null;
        foreach ($events as $recorded) {
            $rows[] = HistoryRow::of($recorded);
            $lastRead = $recorded->id;
        }

        $projectOfRound = self::projectOfRound($rows);
        $rows = array_map(static fn (HistoryRow $row): HistoryRow => $row->inProjectOf($projectOfRound), array_reverse($rows));
        usort($rows, static fn (HistoryRow $a, HistoryRow $b): int => $b->at <=> $a->at);

        return new self($rows, $lastRead);
    }

    // The first row of a round that names a project decides it, so a pushed row joins its round exactly as the page joins it on load.
    /**
     * @param iterable<HistoryRow> $rowsInLedgerOrder
     *
     * @return array<string, string>
     */
    public static function projectOfRound(iterable $rowsInLedgerOrder): array
    {
        $projectOfRound = [];
        foreach ($rowsInLedgerOrder as $row) {
            if (null !== $row->round && null !== $row->project) {
                $projectOfRound[$row->round] ??= $row->project;
            }
        }

        return $projectOfRound;
    }

    // Read after the round join, so a project known only through a reviewer's row counts too. The empty name is left out because the filter reads it as All projects.
    /**
     * @return list<string>
     */
    public function projects(): array
    {
        $projects = [];
        foreach ($this->rows as $row) {
            if (null !== $row->project && '' !== $row->project) {
                $projects[$row->project] = $row->project;
            }
        }

        return array_values($projects);
    }
}
