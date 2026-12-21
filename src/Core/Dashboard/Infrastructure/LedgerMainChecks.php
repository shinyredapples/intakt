<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// From the watcher's `main_check_measured` lines, newest check first by its end, because the lines come in the order the watcher read the runs, not the order they ended.
final readonly class LedgerMainChecks
{
    public const int LAST = 10;

    // The kinds in() reads, so a caller that reads the ledger by kind reads them all.
    public const array KINDS = [LedgerEventKind::MainCheckMeasured];

    public function __construct(
        private MeasuredCheckFields $measured = new MeasuredCheckFields(),
    ) {
    }

    /**
     * @param iterable<RecordedEvent> $events
     *
     * @return array<string, list<array{run: int, attempt: int, completed_at: string, seconds: int}>>
     */
    public function in(iterable $events): array
    {
        $byProject = [];

        foreach ($events as $recorded) {
            $fields = LedgerEventKind::MainCheckMeasured === $recorded->event->kind ? PayloadFields::of($recorded) : null;
            $project = $fields?->text('project');
            $check = $fields instanceof PayloadFields ? $this->measured->of($fields) : null;

            if (null !== $project && null !== $check) {
                // Keyed by run and attempt, because the watcher's per-project lock lives in the install's lock store, and watchers that do not share one store may each record the same attempt.
                $byProject[$project][$check['run'].':'.$check['attempt']] = $check;
            }
        }

        return array_map(fn (array $checks): array => $this->measured->newest($checks, self::LAST), $byProject);
    }
}
